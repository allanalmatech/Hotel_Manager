<?php
declare(strict_types=1);

namespace Hms;

/**
 * Orders, payments, receipts, till shifts and cancellations.
 *
 * Lock order inside every transaction: actor, order, shift, catalog items, stock (by item id), document sequence.
 */
final class Pos
{
    public const METHODS = ['cash' => 'Cash', 'mobile_money' => 'Mobile money', 'card' => 'Card', 'bank_transfer' => 'Bank transfer'];
    public const ACTIONS = [
        'place-order' => 'orders.create', 'pay-order' => 'payments.collect', 'print-receipt' => 'payments.collect',
        'request-cancel' => 'orders.cancel.request', 'decide-cancel' => 'orders.cancel.approve', 'refund-order' => 'refunds.execute',
        'open-till' => ['payments.collect', 'refunds.execute'], 'close-till' => ['payments.collect', 'refunds.execute'],
    ];
    public const REASONS = ['wrong' => 'I entered the wrong item', 'changed' => 'The guest changed their mind', 'finished' => 'The item is finished',
        'slow' => 'It took too long', 'twice' => 'Entered twice'];
    private const SEE_ALL = ['payments.collect', 'orders.cancel.approve', 'refunds.execute'];
    private const BALANCE = '(CAST(o.total AS SIGNED) - CAST(o.cancelled_total AS SIGNED) - CAST(o.paid AS SIGNED) + CAST(o.refunded AS SIGNED))';
    private const PENDING = "EXISTS (SELECT 1 FROM cancellation_requests p WHERE p.order_id = o.id AND p.status = 'pending')";

    private Db $db;
    private Catalog $catalog;
    private Books $books;
    private array $user;
    private array $business;
    private array $outlets;
    private int $property;
    private int $actor;
    /** Set when an action asks the browser to print: [receipt ID, 'original' or 'copy']. */
    public ?array $print = null;

    /** @param array<int,array> $outlets outlets inside the user's work scope */
    public function __construct(Db $db, array $user, array $business, array $outlets)
    {
        $this->db = $db;
        $this->catalog = new Catalog($db);
        $this->books = new Books($db);
        $this->user = $user;
        $this->business = $business;
        $this->outlets = array_column($outlets, null, 'id');
        $this->property = (int)$user['property_id'];
        $this->actor = (int)$user['id'];
    }

    private function may(string|array $permission): bool
    {
        return Platform::allows($this->user, $permission, $this->property);
    }

    public function outletIds(): array
    {
        return array_map('intval', array_keys($this->outlets));
    }

    /** SQL limiting orders to the user's outlets and, for order takers, their own orders. */
    private function visible(): array
    {
        $ids = $this->outletIds();
        if (!$ids) {
            return ['1 = 0', []];
        }
        $sql = 'o.property_id = ? AND o.outlet_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        $args = [$this->property, ...$ids];
        if (!$this->may(self::SEE_ALL)) {
            $sql .= ' AND o.created_by = ?';
            $args[] = $this->actor;
        }
        return [$sql, $args];
    }

    /** @param array{number:string,from:string,to:string,method:string,sheet:int} $find used by the history view only */
    public function orders(string $view, array $find = []): array
    {
        [$scope, $args] = $this->visible();
        if ($view === 'find') {
            [$filter, $more] = $this->historyFilter($find);
            $args = [...$args, ...$more];
        } else {
            $filter = match ($view) {
                'unpaid' => "o.booking_id IS NULL AND o.status = 'submitted' AND " . self::BALANCE . ' > 0',
                'cancel' => self::PENDING,
                'refund' => 'o.booking_id IS NULL AND ' . self::BALANCE . ' < 0',
                default => 'o.business_date = ?',
            };
            if ($view === 'today') {
                $args[] = $this->businessDate();
            }
        }
        $offset = 100 * max(0, ($find['sheet'] ?? 1) - 1);
        return $this->db->all("SELECT o.*, t.name AS outlet, u.name AS staff, " . self::BALANCE . ' AS balance, ' . self::PENDING . " AS pending,
            (SELECT GROUP_CONCAT(CONCAT(l.quantity, ' ', l.name) ORDER BY l.id SEPARATOR ', ') FROM order_lines l WHERE l.order_id = o.id) AS summary
            FROM orders o JOIN outlets t ON t.id = o.outlet_id JOIN users u ON u.id = o.created_by
            WHERE $scope AND $filter ORDER BY o.id DESC LIMIT 100 OFFSET $offset", $args);
    }

    /** Number of orders and their value across every sheet of a search. */
    public function ordersTotal(array $find): array
    {
        [$scope, $args] = $this->visible();
        [$filter, $more] = $this->historyFilter($find);
        return $this->db->one("SELECT COUNT(*) AS n, COALESCE(SUM(CAST(o.total AS SIGNED) - CAST(o.cancelled_total AS SIGNED)), 0) AS value FROM orders o WHERE $scope AND $filter", [...$args, ...$more]);
    }

    private function historyFilter(array $find): array
    {
        $parts = ['1 = 1'];
        $args = [];
        // A scanned receipt starts with R. Anything else is an order number.
        if (preg_match('/^R0*([1-9][0-9]{0,8})$/Di', $find['number'], $match)) {
            $parts[] = 'EXISTS (SELECT 1 FROM receipts r WHERE r.order_id = o.id AND r.number = ?)';
            $args[] = (int)$match[1];
        } elseif ($find['number'] !== '') {
            $parts[] = 'o.number = ?';
            $args[] = ctype_digit($find['number']) ? (int)substr($find['number'], 0, 9) : 0;
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $sign) {
            if ($find[$key] !== '') {
                $parts[] = "o.business_date $sign ?";
                $args[] = $find[$key];
            }
        }
        if ($find['method'] !== '') {
            $parts[] = 'EXISTS (SELECT 1 FROM payments p WHERE p.order_id = o.id AND p.method = ?)';
            $args[] = $find['method'];
        }
        return [implode(' AND ', $parts), $args];
    }

    /**
     * Sales between two business dates, after approved cancellations. Money is what was received and refunded in that period,
     * so it can differ from sales when a bill is paid on another day.
     */
    public function sales(string $from, string $to): array
    {
        $ids = $this->outletIds();
        if (!$ids) {
            return ['days' => [], 'items' => [], 'money' => []];
        }
        $scope = 'o.property_id = ? AND o.outlet_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
        $args = [$this->property, ...$ids];
        $left = '(CAST(l.quantity AS SIGNED) - CAST(l.cancelled_quantity AS SIGNED))';
        $sums = "SUM($left) AS quantity, SUM($left * l.unit_price) AS sales, SUM($left * COALESCE(l.unit_cost, 0)) AS cost, SUM(l.unit_cost IS NULL AND $left > 0) AS unknown";
        $lines = "FROM order_lines l JOIN orders o ON o.id = l.order_id WHERE $scope AND o.business_date BETWEEN ? AND ?";
        $zone = new \DateTimeZone($this->business['timezone']);
        $utc = new \DateTimeZone('UTC');
        $start = (new \DateTimeImmutable($from, $zone))->setTimezone($utc)->format('Y-m-d H:i:s');
        $end = (new \DateTimeImmutable($to, $zone))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s');
        $money = "SELECT x.method, x.amount FROM %s x LEFT JOIN orders eo ON eo.id = x.order_id LEFT JOIN bookings eb ON eb.id = x.booking_id JOIN outlets t ON t.id = COALESCE(eo.outlet_id, eb.outlet_id)
            WHERE " . strtr($scope, ['o.outlet_id' => 't.id', 'o.property_id' => 't.property_id']) . ' AND x.created_at >= ? AND x.created_at < ?';
        return [
            'days' => $this->db->all("SELECT o.business_date AS day, COUNT(DISTINCT o.id) AS orders, $sums $lines GROUP BY o.business_date ORDER BY o.business_date DESC", [...$args, $from, $to]),
            'items' => $this->db->all("SELECT l.item_id, MAX(l.name) AS name, l.kind, $sums $lines GROUP BY l.item_id, l.kind HAVING quantity > 0 ORDER BY sales DESC LIMIT 200", [...$args, $from, $to]),
            'money' => $this->db->all('SELECT method, SUM(amount) AS received, SUM(back) AS refunded FROM (SELECT method, amount, 0 AS back FROM (' . sprintf($money, 'payments') . ') a
                UNION ALL SELECT method, 0, amount FROM (' . sprintf($money, 'refunds') . ') b) t GROUP BY method ORDER BY method', [...$args, $start, $end, ...$args, $start, $end]),
        ];
    }

    public function today(): array
    {
        $date = $this->businessDate();
        return $this->db->one('SELECT COUNT(*) AS orders, COALESCE(SUM(CAST(total AS SIGNED) - CAST(cancelled_total AS SIGNED)), 0) AS sales FROM orders
            WHERE property_id = ? AND created_by = ? AND business_date = ?', [$this->property, $this->actor, $date])
            + $this->db->one('SELECT COALESCE(SUM(p.amount), 0) AS taken FROM payments p WHERE p.property_id = ? AND p.actor_id = ? AND p.created_at >= ?', [$this->property, $this->actor, (new \DateTimeImmutable($date, new \DateTimeZone($this->business['timezone'])))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
    }

    public function pendingCount(): int
    {
        [$scope, $args] = $this->visible();
        return (int)$this->db->one("SELECT COUNT(*) AS n FROM orders o WHERE $scope AND " . self::PENDING, $args)['n'];
    }

    public function order(int $id): array
    {
        [$scope, $args] = $this->visible();
        $order = $this->db->one('SELECT o.*, t.name AS outlet, u.name AS staff, ' . self::BALANCE . ' AS balance
            FROM orders o JOIN outlets t ON t.id = o.outlet_id JOIN users u ON u.id = o.created_by WHERE ' . $scope . ' AND o.id = ?', [...$args, $id]);
        if (!$order) {
            throw new Rejected('Order not found.', 404);
        }
        $order['lines'] = $this->db->all('SELECT * FROM order_lines WHERE order_id = ? ORDER BY id', [$id]);
        $order['payments'] = $this->db->all('SELECT p.*, r.id AS receipt_id, r.number AS receipt_number, u.name AS staff
            FROM payments p JOIN receipts r ON r.payment_id = p.id JOIN users u ON u.id = p.actor_id WHERE p.order_id = ? ORDER BY p.id', [$id]);
        $order['refunds'] = $this->db->all('SELECT f.*, u.name AS staff FROM refunds f JOIN users u ON u.id = f.actor_id WHERE f.order_id = ? ORDER BY f.id', [$id]);
        $order['requests'] = $this->db->all('SELECT c.*, a.name AS requester, b.name AS reviewer FROM cancellation_requests c
            JOIN users a ON a.id = c.requested_by LEFT JOIN users b ON b.id = c.decided_by WHERE c.order_id = ? ORDER BY c.id DESC', [$id]);
        $order['visit'] = $this->db->one('SELECT id FROM visits WHERE order_id = ?', [$id])['id'] ?? null;
        $order['pending'] = null;
        foreach ($order['requests'] as &$request) {
            $request['lines'] = $this->db->all('SELECT x.*, l.name, l.track_stock FROM cancellation_lines x JOIN order_lines l ON l.id = x.order_line_id WHERE x.request_id = ?', [(int)$request['id']]);
            if ($request['status'] === 'pending') {
                $order['pending'] = $request;
            }
        }
        return $order;
    }

    public function receipt(int $id): array
    {
        [$scope, $args] = $this->visible();
        $receipt = $this->db->one('SELECT r.* FROM receipts r JOIN orders o ON o.id = r.order_id WHERE ' . $scope . ' AND r.id = ?', [...$args, $id]);
        if (!$receipt && $this->outlets) {
            $receipt = $this->db->one('SELECT r.* FROM receipts r JOIN bookings b ON b.id = r.booking_id WHERE r.property_id = ? AND r.id = ? AND b.outlet_id IN (' . implode(',', $this->outletIds()) . ')', [$this->property, $id]);
        }
        if (!$receipt) {
            throw new Rejected('Receipt not found.', 404);
        }
        $receipt['snapshot'] = json_decode($receipt['snapshot'], true, 16, JSON_THROW_ON_ERROR);
        $receipt['cancelled_total'] = $receipt['order_id'] === null ? 0 : (int)$this->db->one('SELECT cancelled_total FROM orders WHERE id = ?', [(int)$receipt['order_id']])['cancelled_total'];
        return $receipt;
    }

    public function openShift(): ?array
    {
        return $this->db->one('SELECT s.*, t.name AS outlet FROM till_shifts s JOIN outlets t ON t.id = s.outlet_id WHERE s.open_user_id = ?', [$this->actor]);
    }

    /** Own shifts, or every shift in scope for a reviewer. */
    public function shifts(): array
    {
        $ids = $this->outletIds();
        if (!$ids) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $own = $this->may('tills.review') ? '' : ' AND s.user_id = ' . $this->actor;
        return $this->db->all("SELECT s.*, t.name AS outlet, u.name AS staff FROM till_shifts s JOIN outlets t ON t.id = s.outlet_id JOIN users u ON u.id = s.user_id
            WHERE s.property_id = ? AND s.outlet_id IN ($marks)$own ORDER BY s.id DESC LIMIT 50", [$this->property, ...$ids]);
    }

    public function shiftTotals(int $shift): array
    {
        return $this->db->all('SELECT method, SUM(amount) AS amount, COUNT(*) AS entries FROM payments WHERE shift_id = ? GROUP BY method ORDER BY method', [$shift]);
    }

    public function businessDate(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone($this->business['timezone'])))->format('Y-m-d');
    }

    /** Performs one action and returns the address to show next. */
    public function action(string $action): string
    {
        if (!isset(self::ACTIONS[$action]) || !$this->may(self::ACTIONS[$action])) {
            throw new Rejected('You do not have permission for this action.', 403);
        }
        return $this->db->retry(function () use ($action): string {
            // A locking read first, so later plain reads see everything committed before the locks were granted.
            if (!$this->db->one('SELECT id FROM users WHERE id = ? AND active = 1 AND session_version = ? FOR SHARE', [$this->actor, (int)$this->user['session_version']])) {
                throw new Rejected('Your session is no longer active.', 403);
            }
            return match ($action) {
                'place-order' => $this->placeOrder(),
                'pay-order' => $this->payOrder(),
                'print-receipt' => $this->printReceipt(),
                'request-cancel' => $this->requestCancel(),
                'decide-cancel' => $this->decideCancel(),
                'refund-order' => $this->refund(),
                'open-till' => $this->openTill(),
                'close-till' => $this->closeTill(),
            };
        });
    }

    private function log(string $event, int $subject): void
    {
        $this->db->run('INSERT INTO audit_events (property_id, actor_id, action, subject_id) VALUES (?, ?, ?, ?)', [$this->property, $this->actor, $event, $subject]);
    }

    private function method(): string
    {
        $method = input('method', 20);
        if (!isset(self::METHODS[$method])) {
            throw new Rejected('Choose how the money was paid.');
        }
        return $method;
    }

    private function lockShift(): int
    {
        $shift = $this->db->one('SELECT id FROM till_shifts WHERE open_user_id = ? FOR UPDATE', [$this->actor]);
        if (!$shift) {
            throw new Rejected('Open your till before handling money.', 409);
        }
        return (int)$shift['id'];
    }

    private function lockOrder(): array
    {
        $id = positiveId('order_id');
        [$scope, $args] = $this->visible();
        $order = $this->db->one('SELECT o.* FROM orders o WHERE ' . $scope . ' AND o.id = ? FOR UPDATE', [...$args, $id]);
        if (!$order) {
            throw new Rejected('Order not found.', 404);
        }
        return $order;
    }

    private function hasPending(int $order): bool
    {
        return (bool)$this->db->one("SELECT id FROM cancellation_requests WHERE order_id = ? AND status = 'pending'", [$order]);
    }

    private static function balance(array $order): int
    {
        return (int)$order['total'] - (int)$order['cancelled_total'] - (int)$order['paid'] + (int)$order['refunded'];
    }

    /** @return array<int,int> positive whole quantities keyed by record ID */
    private static function quantities(string $key, int $limit, bool $zero = false): array
    {
        $given = $_POST[$key] ?? [];
        if (!is_array($given) || count($given) > 60) {
            throw new Rejected('Check the quantities.');
        }
        $quantities = [];
        foreach ($given as $id => $quantity) {
            if (!is_int($id) || $id < 1 || !is_string($quantity) || !preg_match('/^[0-9]{0,3}$/D', $quantity) || (int)$quantity > $limit) {
                throw new Rejected('Check the quantities.');
            }
            if ((int)$quantity > 0) {
                $quantities[$id] = (int)$quantity;
            }
        }
        if (!$quantities && !$zero) {
            throw new Rejected('Choose at least one item.');
        }
        ksort($quantities);
        return $quantities;
    }

    private function placeOrder(): string
    {
        $key = requestKey();
        $outlet = positiveId('outlet_id');
        if (!isset($this->outlets[$outlet])) {
            throw new Rejected('That outlet is outside your work scope.', 403);
        }
        $quantities = self::quantities('items', 999);
        $destination = input('destination', 60, false);
        $method = input('method', 20, false) === '' ? null : $this->method();
        if ($method !== null && !$this->may('payments.collect')) {
            throw new Rejected('You do not have permission to take payments.', 403);
        }
        $stay = input('booking_id', 10, false) === '' ? null : positiveId('booking_id');
        if ($stay !== null && $method !== null) {
            throw new Rejected('Choose to be paid now or to put this on the room bill, not both.');
        }
        $hash = hash('sha256', json_encode([$outlet, $quantities, $destination, $method, $stay], JSON_THROW_ON_ERROR));
        $earlier = $this->db->one('SELECT id, number, request_hash, created_by FROM orders WHERE property_id = ? AND request_key = ?', [$this->property, $key]);
        if ($earlier) {
            if ((int)$earlier['created_by'] !== $this->actor || !hash_equals($earlier['request_hash'], $hash)) {
                throw new Rejected('This order was already sent as order ' . $earlier['number'] . '. Clear the basket to start a new one.', 409);
            }
            return $this->afterSale((int)$earlier['id']);
        }
        if ($stay !== null) {
            // The lock keeps the guest from checking out while this is added to their bill.
            $guest = $this->db->one("SELECT b.guest, r.number FROM bookings b JOIN rooms r ON r.id = b.room_id WHERE b.id = ? AND b.property_id = ? AND b.status = 'in' AND b.allow_charges = 1 FOR UPDATE OF b", [$stay, $this->property]);
            if (!$guest) {
                throw new Rejected('This guest has checked out, or pays for each order. Take the payment now.', 409);
            }
            $destination = mb_substr('Room ' . $guest['number'] . ', ' . $guest['guest'], 0, 60);
        }
        $shift = $method === null ? null : $this->lockShift();
        $lines = [];
        $total = 0;
        foreach ($quantities as $item => $quantity) {
            $row = $this->db->one('SELECT i.* FROM catalog_items i JOIN catalog_categories c ON c.id = i.category_id AND c.active = 1
                WHERE i.id = ? AND i.property_id = ? AND i.active = 1 AND i.approval = \'approved\' AND ' . Catalog::SOLD_AT . ' FOR SHARE OF i', [$item, $this->property, $outlet]);
            if (!$row) {
                throw new Rejected('An item in this order is no longer sold here. Reload the page.', 409);
            }
            $lines[] = $row + ['quantity' => $quantity];
            $total += (int)$row['price'] * $quantity;
        }
        if ($total !== Money::input('expected_total', $this->business['currency'], PHP_INT_MAX)) {
            throw new Rejected('A price has changed. Reload the page to see the new total.', 409);
        }
        // Reserve stock before the order number so that the busiest lock is held last.
        foreach ($lines as $line) {
            if ($line['track_stock']) {
                $this->db->one('SELECT quantity FROM stock_balances WHERE outlet_id = ? AND item_id = ? FOR UPDATE', [$outlet, (int)$line['id']]);
            }
        }
        $number = $this->db->next($this->property, 'order');
        $this->db->run('INSERT INTO orders (property_id, outlet_id, booking_id, number, request_key, request_hash, destination, currency, total, business_date, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->property, $outlet, $stay, $number, $key, $hash, $destination, $this->business['currency'], $total, $this->businessDate(), $this->actor]);
        $order = $this->db->id();
        foreach ($lines as $line) {
            $this->db->run('INSERT INTO order_lines (order_id, item_id, name, sku, kind, unit, track_stock, unit_price, unit_cost, quantity) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$order, (int)$line['id'], $line['name'], $line['sku'], $line['kind'], $line['unit'], (int)$line['track_stock'], (int)$line['price'],
                    $line['cost'] === null ? null : (int)$line['cost'], $line['quantity']]);
            if ($line['track_stock']) {
                $this->catalog->move($this->property, $outlet, (int)$line['id'], -$line['quantity'], 'sale', $this->actor, $order);
            }
        }
        $department = $this->books->department($outlet);
        $this->books->post($this->property, $this->actor, null, 'order', $order, 'Order ' . $number, 'Sold at ' . $this->outlets[$outlet]['name'],
            [[Books::GUESTS, $total, $department], [Books::SALES, -$total, $department]]);
        $this->log('order.place', $order);
        if ($method !== null && $total > 0) {
            $this->pay($this->db->one('SELECT * FROM orders WHERE id = ? FOR UPDATE', [$order]), (int)$shift, $key, $method, $total);
        }
        return $this->afterSale($order);
    }

    /** Places an order for one service that is charged by the system, such as a night in a room or a sauna visit. Runs inside the caller's transaction. */
    public static function serviceOrder(Db $db, int $property, int $actor, int $outlet, ?int $booking, string $destination, string $currency, array $item, int $price, int $quantity, string $day, ?string $postDate, string $detail): int
    {
        $total = $price * $quantity;
        $number = $db->next($property, 'order');
        $key = bin2hex(random_bytes(16));
        $db->run('INSERT INTO orders (property_id, outlet_id, booking_id, number, request_key, request_hash, destination, currency, total, business_date, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$property, $outlet, $booking, $number, $key, hash('sha256', $key), $destination, $currency, $total, $day, $actor]);
        $order = $db->id();
        $db->run('INSERT INTO order_lines (order_id, item_id, name, sku, kind, unit, track_stock, unit_price, unit_cost, quantity) VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, ?)',
            [$order, (int)$item['id'], $item['name'], $item['sku'], $item['kind'], $item['unit'], $price, $item['cost'] === null ? null : (int)$item['cost'], $quantity]);
        $books = new Books($db);
        $department = $books->department($outlet);
        $books->post($property, $actor, $postDate, 'order', $order, 'Order ' . $number, $detail, [[Books::GUESTS, $total, $department], [Books::SALES, -$total, $department]]);
        return $order;
    }

    private function afterSale(int $order): string
    {
        $receipt = $this->db->one('SELECT id FROM receipts WHERE order_id = ? ORDER BY id DESC LIMIT 1', [$order]);
        return $receipt ? 'receipt&id=' . $receipt['id'] : 'order&id=' . $order;
    }

    private function payOrder(): string
    {
        $key = requestKey();
        $method = $this->method();
        $order = $this->lockOrder();
        $amount = Money::input('amount', $order['currency']);
        $earlier = $this->db->one('SELECT p.order_id, p.amount, p.method, r.id FROM payments p JOIN receipts r ON r.payment_id = p.id WHERE p.property_id = ? AND p.request_key = ?', [$this->property, $key]);
        if ($earlier) {
            if ((int)$earlier['order_id'] !== (int)$order['id'] || (int)$earlier['amount'] !== $amount || $earlier['method'] !== $method) {
                throw new Rejected('This payment was already recorded. Reload the order.', 409);
            }
            return 'receipt&id=' . $earlier['id'];
        }
        if ($order['booking_id'] !== null) {
            throw new Rejected('This order is on a room bill. Take the payment there.', 409);
        }
        if ($order['status'] !== 'submitted' || $this->hasPending((int)$order['id'])) {
            throw new Rejected('This order is cancelled or waiting for a cancellation decision.', 409);
        }
        return 'receipt&id=' . $this->pay($order, $this->lockShift(), $key, $method, $amount);
    }

    /** Records money received against a locked order and issues its receipt. */
    private function pay(array $order, int $shift, string $key, string $method, int $amount): int
    {
        $balance = self::balance($order);
        if ($amount < 1 || $amount > $balance) {
            throw new Rejected('The amount must be between 1 and the balance of ' . Money::format(max(0, $balance), $order['currency']) . '.');
        }
        $tendered = $amount;
        if ($method === 'cash' && input('tendered', 24, false) !== '') {
            $tendered = Money::input('tendered', $order['currency']);
            if ($tendered < $amount) {
                throw new Rejected('The cash received is less than the amount to pay.');
            }
        }
        $reference = input('reference', 60, false);
        $this->db->run('INSERT INTO payments (property_id, order_id, shift_id, request_key, method, amount, tendered, reference, actor_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->property, (int)$order['id'], $shift, $key, $method, $amount, $tendered, $reference, $this->actor]);
        $payment = $this->db->id();
        $this->db->run('UPDATE orders SET paid = paid + ? WHERE id = ?', [$amount, (int)$order['id']]);
        $number = $this->db->next($this->property, 'receipt');
        $this->postMoney('payment', $payment, $order, $method, $amount, sprintf('R%06d', $number), 'Order ' . $order['number'] . ' paid at ' . $this->outlets[(int)$order['outlet_id']]['name']);
        $lines = [];
        foreach ($this->db->all('SELECT name, sku, unit, unit_price, quantity - cancelled_quantity AS quantity FROM order_lines WHERE order_id = ? ORDER BY id', [(int)$order['id']]) as $line) {
            if ((int)$line['quantity'] > 0) {
                $lines[] = ['name' => $line['name'], 'sku' => $line['sku'], 'unit' => $line['unit'], 'price' => (int)$line['unit_price'], 'quantity' => (int)$line['quantity']];
            }
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone($this->business['timezone']));
        $snapshot = ['business' => $this->business['name'], 'contact' => $this->business['contact'], 'outlet' => $this->outlets[(int)$order['outlet_id']]['name'],
            'order' => (int)$order['number'], 'destination' => $order['destination'], 'issued' => $now->format('Y-m-d H:i'), 'cashier' => $this->user['name'],
            'currency' => $order['currency'], 'lines' => $lines, 'total' => (int)$order['total'] - (int)$order['cancelled_total'],
            'paid_before' => (int)$order['paid'] - (int)$order['refunded'], 'method' => self::METHODS[$method], 'reference' => $reference,
            'amount' => $amount, 'tendered' => $tendered, 'balance' => $balance - $amount];
        // The guest shows this paper to get back what the staff keep for them.
        $visit = $this->db->one("SELECT number, tag, kept FROM visits WHERE order_id = ? AND status = 'in' AND (tag <> '' OR kept <> '')", [(int)$order['id']]);
        $snapshot += $visit ? ['visit' => $visit] : [];
        $this->db->run('INSERT INTO receipts (property_id, number, order_id, payment_id, snapshot, prints) VALUES (?, ?, ?, ?, ?, 1)',
            [$this->property, $number, (int)$order['id'], $payment, json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        $receipt = $this->db->id();
        $this->print = [$receipt, 'original'];
        $this->log('payment.collect', $payment);
        return $receipt;
    }

    /** Money from a guest is positive, money given back is negative. */
    private function postMoney(string $source, int $id, array $order, string $method, int $amount, string $document, string $detail): void
    {
        $department = $this->books->department((int)$order['outlet_id']);
        $this->books->post($this->property, $this->actor, null, $source, $id, $document, $detail, [[Books::MONEY[$method], $amount, $department], [Books::GUESTS, -$amount, $department]]);
    }

    private function printReceipt(): string
    {
        $id = positiveId('receipt_id');
        $this->receipt($id);
        $this->db->run('UPDATE receipts SET prints = prints + 1 WHERE id = ?', [$id]);
        $this->log('receipt.reprint', $id);
        $this->print = [$id, 'copy'];
        return 'receipt&id=' . $id;
    }

    private function requestCancel(): string
    {
        $order = $this->lockOrder();
        $id = (int)$order['id'];
        if ($order['status'] !== 'submitted' || $this->hasPending($id)) {
            throw new Rejected('This order is already cancelled or waiting for a decision.', 409);
        }
        $lines = array_column($this->db->all('SELECT id, quantity - cancelled_quantity AS remaining FROM order_lines WHERE order_id = ?', [$id]), 'remaining', 'id');
        $quantities = self::quantities('lines', 999);
        $choice = input('reason_choice', 30, false);
        $reason = self::REASONS[$choice] ?? input('reason', 200);
        foreach ($quantities as $line => $quantity) {
            if (!isset($lines[$line]) || $quantity > (int)$lines[$line]) {
                throw new Rejected('You can only cancel what is still on this order.');
            }
        }
        $this->db->run('INSERT INTO cancellation_requests (property_id, order_id, reason, requested_by) VALUES (?, ?, ?, ?)', [$this->property, $id, $reason, $this->actor]);
        $request = $this->db->id();
        foreach ($quantities as $line => $quantity) {
            $this->db->run('INSERT INTO cancellation_lines (request_id, order_line_id, quantity) VALUES (?, ?, ?)', [$request, $line, $quantity]);
        }
        $this->log('cancel.request', $request);
        return 'order&id=' . $id;
    }

    private function decideCancel(): string
    {
        $order = $this->lockOrder();
        $id = (int)$order['id'];
        $requestId = positiveId('request_id');
        $request = $this->db->one("SELECT * FROM cancellation_requests WHERE id = ? AND order_id = ? AND status = 'pending' FOR UPDATE", [$requestId, $id]);
        if (!$request) {
            throw new Rejected('This request has already been decided.', 409);
        }
        $own = (int)$request['requested_by'] === $this->actor;
        // The property owner may be the only reviewer, so the protected owner role can close its own request. It is audited separately.
        if ($own && empty($this->user['protected_role'])) {
            throw new Rejected('Someone else must review a cancellation you requested.', 403);
        }
        $decision = input('decision', 10);
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw new Rejected('Choose to approve or reject the request.');
        }
        $note = input('decision_note', 200, $decision === 'rejected');
        if ($decision === 'approved') {
            $returned = self::quantities('returned', 999, true);
            $lines = $this->db->all('SELECT x.quantity, l.id, l.item_id, l.unit_price, l.unit_cost, l.track_stock FROM cancellation_lines x JOIN order_lines l ON l.id = x.order_line_id WHERE x.request_id = ? ORDER BY l.item_id', [$requestId]);
            $byLine = array_column($lines, null, 'id');
            foreach ($returned as $line => $quantity) {
                if (!isset($byLine[$line]) || !$byLine[$line]['track_stock'] || $quantity > (int)$byLine[$line]['quantity']) {
                    throw new Rejected('Only cancelled stock items can be returned to the shelf.');
                }
            }
            $value = 0;
            $wasted = 0;
            foreach ($lines as $line) {
                $lineId = (int)$line['id'];
                $value += (int)$line['unit_price'] * (int)$line['quantity'];
                $this->db->run('UPDATE order_lines SET cancelled_quantity = cancelled_quantity + ? WHERE id = ?', [(int)$line['quantity'], $lineId]);
                $wasted += $line['track_stock'] ? (int)$line['unit_cost'] * (int)$line['quantity'] : 0;
                if (isset($returned[$lineId])) {
                    $this->db->run('UPDATE cancellation_lines SET returned_quantity = ? WHERE request_id = ? AND order_line_id = ?', [$returned[$lineId], $requestId, $lineId]);
                    $wasted -= $this->catalog->move($this->property, (int)$order['outlet_id'], (int)$line['item_id'], $returned[$lineId], 'returned', $this->actor, $id);
                }
            }
            $left = (int)$this->db->one('SELECT COALESCE(SUM(quantity - cancelled_quantity), 0) AS n FROM order_lines WHERE order_id = ?', [$id])['n'];
            // What came back is worth stock again. The rest was used up without a sale.
            $department = $this->books->department((int)$order['outlet_id']);
            $this->books->post($this->property, $this->actor, null, 'cancel', $requestId, 'Order ' . $order['number'], 'Cancelled: ' . $request['reason'],
                [[Books::SALES, $value, $department], [Books::GUESTS, -$value, $department], [Books::STOCK_LOST, $wasted, $department], [Books::GOODS_SOLD, -$wasted, $department]]);
            $this->db->run('UPDATE orders SET cancelled_total = cancelled_total + ?, status = ? WHERE id = ?', [$value, $left === 0 ? 'cancelled' : 'submitted', $id]);
        }
        $this->db->run('UPDATE cancellation_requests SET status = ?, decided_by = ?, decided_at = UTC_TIMESTAMP(6), decision_note = ? WHERE id = ?', [$decision, $this->actor, $note, $requestId]);
        $this->log('cancel.' . $decision . ($own ? '.own' : ''), $requestId);
        return 'order&id=' . $id;
    }

    private function refund(): string
    {
        $key = requestKey();
        $method = $this->method();
        $order = $this->lockOrder();
        $id = (int)$order['id'];
        if ($this->db->one('SELECT id FROM refunds WHERE property_id = ? AND request_key = ? AND order_id = ?', [$this->property, $key, $id])) {
            return 'order&id=' . $id;
        }
        if ($order['booking_id'] !== null) {
            throw new Rejected('This order is on a room bill. Give the money back there.', 409);
        }
        $due = -self::balance($order);
        $amount = Money::input('amount', $order['currency']);
        if ($amount < 1 || $amount > $due) {
            throw new Rejected('The refund due on this order is ' . Money::format(max(0, $due), $order['currency']) . '.', 409);
        }
        $shift = $method === 'cash' ? $this->lockShift() : null;
        $this->db->run('INSERT INTO refunds (property_id, order_id, shift_id, request_key, method, amount, reference, actor_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->property, $id, $shift, $key, $method, $amount, input('reference', 60, false), $this->actor]);
        $refund = $this->db->id();
        $this->db->run('UPDATE orders SET refunded = refunded + ? WHERE id = ?', [$amount, $id]);
        $this->postMoney('refund', $refund, $order, $method, -$amount, 'Order ' . $order['number'], 'Money given back');
        $this->log('refund.execute', $refund);
        return 'order&id=' . $id;
    }

    private function openTill(): string
    {
        $outlet = positiveId('outlet_id');
        if (!isset($this->outlets[$outlet])) {
            throw new Rejected('That outlet is outside your work scope.', 403);
        }
        if ($this->db->one('SELECT id FROM till_shifts WHERE open_user_id = ? FOR UPDATE', [$this->actor])) {
            throw new Rejected('Your till is already open.', 409);
        }
        $this->db->run('INSERT INTO till_shifts (property_id, outlet_id, user_id, open_user_id, opening_float) VALUES (?, ?, ?, ?, ?)',
            [$this->property, $outlet, $this->actor, $this->actor, Money::input('opening_float', $this->business['currency'])]);
        $this->log('till.open', $this->db->id());
        return $this->may('orders.create') ? 'pos&outlet=' . $outlet : 'till';
    }

    private function closeTill(): string
    {
        $shift = $this->lockShift();
        $row = $this->db->one("SELECT s.opening_float
            + (SELECT COALESCE(SUM(p.amount), 0) FROM payments p WHERE p.shift_id = s.id AND p.method = 'cash')
            - (SELECT COALESCE(SUM(f.amount), 0) FROM refunds f WHERE f.shift_id = s.id AND f.method = 'cash')
            - (SELECT COALESCE(SUM(x.amount), 0) FROM expenses x WHERE x.shift_id = s.id AND x.status = 'paid') AS expected, s.outlet_id
            FROM till_shifts s WHERE s.id = ?", [$shift]);
        $expected = (int)$row['expected'];
        $counted = Money::input('counted_cash', $this->business['currency']);
        $note = input('note', 200, false);
        if ($counted !== $expected && $note === '') {
            throw new Rejected('Your count does not match the recorded sales. Count again, or add a note and close the till.');
        }
        $this->db->run('UPDATE till_shifts SET open_user_id = NULL, closed_at = UTC_TIMESTAMP(6), expected_cash = ?, counted_cash = ?, note = ? WHERE id = ?', [$expected, $counted, $note, $shift]);
        $department = $this->books->department((int)$row['outlet_id']);
        $this->books->post($this->property, $this->actor, null, 'till', $shift, 'Shift ' . $shift, ($counted < $expected ? 'Till short: ' : 'Till over: ') . $note,
            [[Books::CASH, $counted - $expected, $department], [Books::TILL_GAP, $expected - $counted, $department]]);
        $this->log('till.close', $shift);
        return 'till';
    }
}
