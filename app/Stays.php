<?php
declare(strict_types=1);

namespace Hms;

/**
 * Rooms, bookings, check-in, check-out and the guest's bill.
 *
 * A bill is the orders put on a booking, one of them for each night, less the money received for the booking.
 * Lock order inside every transaction: actor, booking, till shift, room nights, document sequence.
 */
final class Stays
{
    public const ACTIONS = [
        'book' => 'bookings.manage', 'check-in' => 'bookings.manage', 'check-out' => 'bookings.manage', 'change-stay' => 'bookings.manage', 'cancel-booking' => 'bookings.manage',
        'pay-bill' => 'payments.collect', 'refund-bill' => 'refunds.execute', 'keep-deposit' => 'orders.cancel.approve', 'mark-room' => ['rooms.clean', 'bookings.manage'],
        'save-type' => 'rooms.manage', 'save-room' => 'rooms.manage', 'close-room' => 'rooms.manage', 'open-room' => 'rooms.manage',
    ];
    public const PAGES = ['rooms', 'bookings', 'book', 'stay', 'roomsetup'];
    public const ID_KINDS = ['National ID', 'Passport', 'Driving permit', 'Other'];
    private const HOLDS = ['24', '48', '168'];
    private const LONGEST = 365;
    /** What the guest owes now. Money paid ahead makes it negative. */
    private const OWES = '((SELECT COALESCE(SUM(CAST(o.total AS SIGNED) - CAST(o.cancelled_total AS SIGNED)), 0) FROM orders o WHERE o.booking_id = b.id) - CAST(b.paid AS SIGNED) + CAST(b.refunded AS SIGNED) + CAST(b.kept AS SIGNED))';
    private const LIST = 'SELECT b.*, r.number AS room, r.floor, r.clean, i.name AS type, ' . self::OWES . ' AS owes, (SELECT COUNT(*) FROM room_nights n WHERE n.booking_id = b.id AND n.order_id IS NULL) AS nights_left
        FROM bookings b JOIN rooms r ON r.id = b.room_id JOIN room_types t ON t.id = r.type_id JOIN catalog_items i ON i.id = t.item_id';

    private Db $db;
    private Books $books;
    private array $user;
    private array $business;
    private array $outlets;
    private int $property;
    private int $actor;
    private string $today;
    public ?array $print = null;

    /** @param array<int,array> $outlets outlets inside the user's work scope */
    public function __construct(Db $db, array $user, array $business, array $outlets)
    {
        $this->db = $db;
        $this->books = new Books($db);
        $this->user = $user;
        $this->business = $business;
        $this->outlets = array_column($outlets, null, 'id');
        $this->property = (int)$user['property_id'];
        $this->actor = (int)$user['id'];
        $this->today = (new \DateTimeImmutable('now', new \DateTimeZone($business['timezone'])))->format('Y-m-d');
    }

    private function may(string|array $permission): bool
    {
        return Platform::allows($this->user, $permission, $this->property);
    }

    private function inScope(string $column): array
    {
        $ids = array_map('intval', array_keys($this->outlets));
        return $ids ? ["$column IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', $ids] : ['1 = 0', []];
    }

    // ---- Reading

    /** Puts finished nights on the bills and frees rooms whose hold ran out. Cheap when there is nothing to do, so every page can ask. */
    public function catchUp(): void
    {
        foreach ($this->db->all("SELECT id FROM bookings WHERE property_id = ? AND status = 'held' AND hold_until < UTC_TIMESTAMP()", [$this->property]) as $row) {
            $this->db->retry(function () use ($row): void {
                if ($this->db->run("UPDATE bookings SET status = 'cancelled', end_note = 'The hold ran out.' WHERE id = ? AND status = 'held' AND hold_until < UTC_TIMESTAMP()", [(int)$row['id']])) {
                    $this->db->run('DELETE FROM room_nights WHERE booking_id = ?', [(int)$row['id']]);
                }
            });
        }
        foreach ($this->db->all("SELECT DISTINCT b.id FROM bookings b JOIN room_nights n ON n.booking_id = b.id WHERE b.property_id = ? AND b.status = 'in' AND n.order_id IS NULL AND n.night < ?", [$this->property, $this->today]) as $row) {
            $this->db->retry(function () use ($row): void {
                $booking = $this->db->one("SELECT * FROM bookings WHERE id = ? AND status = 'in' FOR UPDATE", [(int)$row['id']]);
                if ($booking) {
                    foreach ($this->db->all('SELECT night FROM room_nights WHERE booking_id = ? AND order_id IS NULL AND night < ? ORDER BY night', [(int)$booking['id'], $this->today]) as $night) {
                        $this->chargeNight($booking, $night['night']);
                    }
                }
            });
        }
    }

    public function types(): array
    {
        [$scope, $args] = $this->inScope('t.outlet_id');
        return $this->db->all("SELECT t.*, i.name, i.price, o.name AS outlet FROM room_types t JOIN catalog_items i ON i.id = t.item_id JOIN outlets o ON o.id = t.outlet_id WHERE t.property_id = ? AND $scope ORDER BY i.price", [$this->property, ...$args]);
    }

    /** Every room with who is in it, who comes today, and whether it is closed. */
    public function rooms(bool $retired = false): array
    {
        [$scope, $args] = $this->inScope('t.outlet_id');
        $rooms = $this->db->all("SELECT r.*, i.name AS type, i.price, t.sleeps, c.reason AS closed, c.id AS closure_id,
            (SELECT MAX(x.night) FROM room_nights x WHERE x.closure_id = c.id) AS closed_to
            FROM rooms r JOIN room_types t ON t.id = r.type_id JOIN catalog_items i ON i.id = t.item_id
            LEFT JOIN room_nights n ON n.room_id = r.id AND n.night = ? LEFT JOIN room_closures c ON c.id = n.closure_id
            WHERE r.property_id = ? AND $scope" . ($retired ? '' : ' AND r.retired_on IS NULL') . ' ORDER BY LENGTH(r.number), r.number', [$this->today, $this->property, ...$args]);
        [$scope, $args] = $this->inScope('b.outlet_id');
        $stays = $this->db->all(self::LIST . " WHERE b.property_id = ? AND $scope AND (b.status = 'in' OR (b.status IN ('held', 'booked') AND b.arrive <= ?)) ORDER BY b.arrive", [$this->property, ...$args, $this->today]);
        foreach ($rooms as &$room) {
            $room['guest'] = $room['arrival'] = null;
            foreach ($stays as $stay) {
                if ((int)$stay['room_id'] === (int)$room['id']) {
                    $room[$stay['status'] === 'in' ? 'guest' : 'arrival'] = $stay;
                }
            }
        }
        return $rooms;
    }

    /** Rooms free for every night of a stay. */
    public function free(string $arrive, string $leave, int $except = 0): array
    {
        [$scope, $args] = $this->inScope('t.outlet_id');
        return $this->db->all("SELECT r.*, i.name AS type, i.price, t.sleeps, EXISTS (SELECT 1 FROM bookings g WHERE g.room_id = r.id AND g.status = 'in' AND g.id <> ?) AS occupied
            FROM rooms r JOIN room_types t ON t.id = r.type_id JOIN catalog_items i ON i.id = t.item_id WHERE r.property_id = ? AND r.retired_on IS NULL AND $scope
            AND NOT EXISTS (SELECT 1 FROM room_nights n WHERE n.room_id = r.id AND n.night >= ? AND n.night < ? AND (n.booking_id IS NULL OR n.booking_id <> ?))
            ORDER BY i.price, LENGTH(r.number), r.number", [$except, $this->property, ...$args, $arrive, $leave, $except]);
    }

    /** What stands in each room on each night: [room ID][night] => booking or closure. */
    public function calendar(string $from, string $to): array
    {
        [$scope, $args] = $this->inScope('t.outlet_id');
        $nights = [];
        foreach ($this->db->all("SELECT n.room_id, n.night, n.booking_id, n.closure_id, COALESCE(b.guest, c.reason) AS label, b.status, b.paid FROM room_nights n JOIN rooms r ON r.id = n.room_id JOIN room_types t ON t.id = r.type_id
            LEFT JOIN bookings b ON b.id = n.booking_id LEFT JOIN room_closures c ON c.id = n.closure_id WHERE r.property_id = ? AND $scope AND n.night BETWEEN ? AND ?", [$this->property, ...$args, $from, $to]) as $row) {
            $nights[(int)$row['room_id']][$row['night']] = $row;
        }
        return $nights;
    }

    public function find(string $words): array
    {
        [$scope, $args] = $this->inScope('b.outlet_id');
        $like = '%' . addcslashes($words, '%_\\') . '%';
        return $this->db->all(self::LIST . " WHERE b.property_id = ? AND $scope AND (b.guest LIKE ? OR b.phone LIKE ? OR b.number = ?) ORDER BY b.arrive DESC LIMIT 50", [$this->property, ...$args, $like, $like, ctype_digit($words) ? (int)substr($words, 0, 9) : 0]);
    }

    public function booking(int $id): array
    {
        [$scope, $args] = $this->inScope('b.outlet_id');
        $booking = $this->db->one(self::LIST . " WHERE b.property_id = ? AND $scope AND b.id = ?", [$this->property, ...$args, $id]);
        if (!$booking) {
            throw new Rejected('Booking not found.', 404);
        }
        if (!$this->may('bookings.manage')) {
            $booking['id_number'] = $booking['id_kind'] = '';
        }
        $booking['charges'] = $this->charges($id);
        $booking['payments'] = $this->db->all('SELECT p.*, r.id AS receipt_id, r.number AS receipt_number, u.name AS staff FROM payments p JOIN receipts r ON r.payment_id = p.id JOIN users u ON u.id = p.actor_id WHERE p.booking_id = ? ORDER BY p.id', [$id]);
        $booking['refunds'] = $this->db->all('SELECT f.*, u.name AS staff FROM refunds f JOIN users u ON u.id = f.actor_id WHERE f.booking_id = ? ORDER BY f.id', [$id]);
        $booking['coming'] = $this->coming($booking);
        return $booking;
    }

    private function charges(int $booking): array
    {
        return $this->db->all("SELECT o.id, o.number, o.outlet_id, o.business_date, o.status, n.night, t.name AS outlet, u.name AS staff, CAST(o.total AS SIGNED) - CAST(o.cancelled_total AS SIGNED) AS amount,
            EXISTS (SELECT 1 FROM cancellation_requests c WHERE c.order_id = o.id AND c.status = 'pending') AS pending,
            (SELECT GROUP_CONCAT(CONCAT(l.quantity - l.cancelled_quantity, ' ', l.name) ORDER BY l.id SEPARATOR ', ') FROM order_lines l WHERE l.order_id = o.id AND l.quantity > l.cancelled_quantity) AS summary
            FROM orders o JOIN outlets t ON t.id = o.outlet_id JOIN users u ON u.id = o.created_by LEFT JOIN room_nights n ON n.order_id = o.id WHERE o.booking_id = ? ORDER BY o.business_date, o.id", [$booking]);
    }

    /** Price of the booked nights that are not on the bill yet. */
    private function coming(array $booking): int
    {
        return in_array($booking['status'], ['held', 'booked', 'in'], true)
            ? (int)$booking['rate'] * (int)$this->db->one('SELECT COUNT(*) AS n FROM room_nights WHERE booking_id = ? AND order_id IS NULL', [(int)$booking['id']])['n'] : 0;
    }

    /** Guests who may put orders on their room, for the people taking those orders at any outlet. */
    public static function inHouse(Db $db, int $property): array
    {
        return $db->all("SELECT b.id, b.guest, r.number AS room FROM bookings b JOIN rooms r ON r.id = b.room_id WHERE b.property_id = ? AND b.status = 'in' AND b.allow_charges = 1 ORDER BY LENGTH(r.number), r.number", [$property]);
    }

    // ---- Changing

    /** Performs one action and returns the address to show next. */
    public function action(string $action): string
    {
        if (!isset(self::ACTIONS[$action]) || !$this->may(self::ACTIONS[$action])) {
            throw new Rejected('You do not have permission for this action.', 403);
        }
        try {
            return $this->db->retry(function () use ($action): string {
                if (!$this->db->one('SELECT id FROM users WHERE id = ? AND active = 1 AND session_version = ? FOR SHARE', [$this->actor, (int)$this->user['session_version']])) {
                    throw new Rejected('Your session is no longer active.', 403);
                }
                return match ($action) {
                    'book' => $this->book(),
                    'check-in' => $this->checkIn(),
                    'check-out' => $this->checkOut(),
                    'change-stay' => $this->changeStay(),
                    'cancel-booking' => $this->cancelBooking(),
                    'pay-bill' => $this->pay(),
                    'refund-bill' => $this->refund(),
                    'keep-deposit' => $this->keepDeposit(),
                    'mark-room' => $this->markRoom(),
                    'save-type' => $this->saveType(),
                    'save-room' => $this->saveRoom(),
                    'close-room' => $this->closeRoom(),
                    'open-room' => $this->openRoom(),
                };
            });
        } catch (\mysqli_sql_exception $error) {
            if ($error->getCode() === 1062) {
                throw new Rejected(in_array($action, ['save-type', 'save-room'], true) ? 'That name or number is already in use.' : 'Someone else just took that room. Choose another one.', 409);
            }
            throw $error;
        }
    }

    private function log(string $event, int $subject): void
    {
        $this->db->run('INSERT INTO audit_events (property_id, actor_id, action, subject_id) VALUES (?, ?, ?, ?)', [$this->property, $this->actor, $event, $subject]);
    }

    private static function day(string $key): string
    {
        $value = input($key, 10);
        if (!preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D', $value) || !checkdate((int)substr($value, 5, 2), (int)substr($value, 8, 2), (int)substr($value, 0, 4))) {
            throw new Rejected('Check the dates.');
        }
        return $value;
    }

    /** @return string[] every night from the first day up to, but not including, the leaving day */
    private static function nights(string $arrive, string $leave): array
    {
        $nights = [];
        for ($day = new \DateTimeImmutable($arrive); $day->format('Y-m-d') < $leave && count($nights) <= self::LONGEST; $day = $day->modify('+1 day')) {
            $nights[] = $day->format('Y-m-d');
        }
        if (!$nights || count($nights) > self::LONGEST) {
            throw new Rejected('The leaving day must come after the arriving day, and within one year.');
        }
        return $nights;
    }

    private static function count(string $key, int $least, int $most): int
    {
        $value = input($key, 2);
        if (!ctype_digit($value) || (int)$value < $least || (int)$value > $most) {
            throw new Rejected('Check the number of guests.');
        }
        return (int)$value;
    }

    private function lockBooking(string ...$statuses): array
    {
        [$scope, $args] = $this->inScope('b.outlet_id');
        $booking = $this->db->one("SELECT b.* FROM bookings b WHERE b.property_id = ? AND $scope AND b.id = ? FOR UPDATE", [$this->property, ...$args, positiveId('booking_id')]);
        if (!$booking) {
            throw new Rejected('Booking not found.', 404);
        }
        if (!in_array($booking['status'], $statuses, true)) {
            throw new Rejected('This booking has changed. Reload the page.', 409);
        }
        return $booking;
    }

    private function room(int $id): array
    {
        [$scope, $args] = $this->inScope('t.outlet_id');
        $room = $this->db->one("SELECT r.*, t.outlet_id, t.sleeps, t.item_id, i.price, i.name AS type FROM rooms r JOIN room_types t ON t.id = r.type_id JOIN catalog_items i ON i.id = t.item_id
            WHERE r.id = ? AND r.property_id = ? AND r.retired_on IS NULL AND $scope FOR UPDATE OF r", [$id, $this->property, ...$args]);
        if (!$room) {
            throw new Rejected('Room not found.', 404);
        }
        return $room;
    }

    /** Takes a room for some nights, or says who has it. */
    private function take(array $room, array $nights, string $column, int $owner): void
    {
        $marks = implode(',', array_fill(0, count($nights), '?'));
        $taken = $this->db->one("SELECT MIN(night) AS night FROM room_nights WHERE room_id = ? AND night IN ($marks)", [(int)$room['id'], ...$nights])['night'];
        if ($taken !== null) {
            throw new Rejected('Room ' . $room['number'] . ' is taken on ' . (new \DateTimeImmutable($taken))->format('j F') . '. Choose another room or other dates.', 409);
        }
        foreach ($nights as $night) {
            $this->db->run("INSERT INTO room_nights (room_id, night, $column) VALUES (?, ?, ?)", [(int)$room['id'], $night, $owner]);
        }
    }

    private function ready(array $room, int $booking): void
    {
        if ($this->db->one("SELECT id FROM bookings WHERE room_id = ? AND status = 'in' AND id <> ?", [(int)$room['id'], $booking])) {
            throw new Rejected('The last guest has not checked out of room ' . $room['number'] . ' yet.', 409);
        }
        if (!$room['clean']) {
            throw new Rejected('Room ' . $room['number'] . ' still needs cleaning. Choose another room, or mark it clean first.', 409);
        }
    }

    private function book(): string
    {
        $key = requestKey();
        $earlier = $this->db->one('SELECT id FROM bookings WHERE property_id = ? AND request_key = ? ORDER BY id LIMIT 1', [$this->property, $key]);
        if ($earlier) {
            return 'stay&id=' . $earlier['id'];
        }
        [$arrive, $leave] = [self::day('arrive'), self::day('leave')];
        $nights = self::nights($arrive, $leave);
        if ($arrive < $this->today || $arrive > (new \DateTimeImmutable($this->today))->modify('+2 years')->format('Y-m-d')) {
            throw new Rejected('Choose an arriving day from today, up to two years ahead.');
        }
        $chosen = $_POST['rooms'] ?? [];
        if (!is_array($chosen) || !$chosen || count($chosen) > 30 || array_filter($chosen, static fn($id): bool => !is_string($id) || !preg_match('/^[1-9][0-9]{0,8}$/D', $id))) {
            throw new Rejected('Choose at least one room.');
        }
        $chosen = array_unique(array_map('intval', $chosen));
        sort($chosen);
        $guest = input('guest', 100);
        $phone = input('phone', 30, false);
        [$adults, $children] = [self::count('adults', 1, 20), self::count('children', 0, 20)];
        $note = input('note', 200, false);
        $here = input('here', 1, false) === '1';
        $hold = input('hold', 3, false);
        if (($here && $arrive !== $this->today) || ($hold !== '' && !in_array($hold, self::HOLDS, true))) {
            throw new Rejected('Check the booking details.');
        }
        $agreed = input('rate', 24, false) === '' ? null : Money::input('rate', $this->business['currency']);
        if ($agreed !== null && !$this->may('rooms.manage')) {
            throw new Rejected('Only a person who sets room prices can agree another price.', 403);
        }
        $first = 0;
        foreach ($chosen as $id) {
            $room = $this->room($id);
            $number = $this->db->next($this->property, 'booking');
            $this->db->run('INSERT INTO bookings (property_id, outlet_id, number, request_key, room_id, first_room_id, status, guest, phone, adults, children, arrive, `leave`, rate, hold_until, note, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP() + INTERVAL ? HOUR, ?, ?)', [$this->property, (int)$room['outlet_id'], $number, $key, $id, $id, $hold === '' || $here ? 'booked' : 'held', $guest, $phone,
                    $adults, $children, $arrive, $leave, $agreed ?? (int)$room['price'], $hold === '' || $here ? null : (int)$hold, $note, $this->actor]);
            $booking = $this->db->id();
            $this->take($room, $nights, 'booking_id', $booking);
            $this->log('booking.create', $booking);
            $first = $first ?: $booking;
            if ($here) {
                $this->ready($room, $booking);
                $this->enter($this->db->one('SELECT * FROM bookings WHERE id = ? FOR UPDATE', [$booking]));
            }
        }
        return count($chosen) === 1 ? 'stay&id=' . $first : 'bookings&from=' . $arrive;
    }

    private function checkIn(): string
    {
        $booking = $this->lockBooking('held', 'booked');
        $id = (int)$booking['id'];
        if ($booking['arrive'] > $this->today) {
            throw new Rejected('This booking starts on ' . $booking['arrive'] . '. Change its dates first.', 409);
        }
        if ($booking['leave'] <= $this->today) {
            throw new Rejected('This booking has already ended. Change its dates first.', 409);
        }
        $kind = input('id_kind', 30, false);
        if ($kind !== '' && !in_array($kind, self::ID_KINDS, true)) {
            throw new Rejected('Choose the kind of ID.');
        }
        $this->ready($this->room((int)$booking['room_id']), $id);
        $this->db->run('UPDATE bookings SET guest = ?, phone = ?, id_kind = ?, id_number = ?, adults = ?, children = ?, allow_charges = ? WHERE id = ?', [input('guest', 100), input('phone', 30, false), $kind, input('id_number', 60, false),
            self::count('adults', 1, 20), self::count('children', 0, 20), (int)(input('allow_charges', 1, false) === '1'), $id]);
        // Nights before a late arrival are not charged.
        $this->db->run('DELETE FROM room_nights WHERE booking_id = ? AND night < ?', [$id, $this->today]);
        $this->enter($booking);
        return 'stay&id=' . $id;
    }

    /** Opens the bill: the deposit now counts against it, and the first night goes on it. */
    private function enter(array $booking): void
    {
        $id = (int)$booking['id'];
        $this->db->run("UPDATE bookings SET status = 'in', hold_until = NULL, arrive = ?, checked_in_by = ?, checked_in_at = UTC_TIMESTAMP() WHERE id = ?", [$this->today, $this->actor, $id]);
        $deposit = (int)$booking['paid'] - (int)$booking['refunded'] - (int)$booking['kept'];
        $department = $this->books->department((int)$booking['outlet_id']);
        $this->books->post($this->property, $this->actor, null, 'check-in', $id, 'Booking ' . $booking['number'], 'Deposit moved to the bill of ' . $booking['guest'], [[Books::DEPOSITS, $deposit, $department], [Books::GUESTS, -$deposit, $department]]);
        $this->chargeNight(['checked_in_by' => $this->actor] + $booking, $this->today);
        $this->log('booking.check-in', $id);
    }

    /** Adds one night to the bill as an order. The booking must be locked. */
    private function chargeNight(array $booking, string $night): void
    {
        $row = $this->db->one('SELECT n.order_id, r.id, r.number, i.id AS item_id, i.name, i.sku, i.kind, i.unit, i.cost FROM room_nights n JOIN rooms r ON r.id = n.room_id JOIN room_types t ON t.id = r.type_id JOIN catalog_items i ON i.id = t.item_id
            WHERE n.booking_id = ? AND n.night = ? FOR UPDATE OF n', [(int)$booking['id'], $night]);
        if (!$row || $row['order_id'] !== null) {
            return;
        }
        $rate = (int)$booking['rate'];
        [$outlet, $actor] = [(int)$booking['outlet_id'], (int)$booking['checked_in_by']];
        $number = $this->db->next($this->property, 'order');
        $key = bin2hex(random_bytes(16));
        $this->db->run('INSERT INTO orders (property_id, outlet_id, booking_id, number, request_key, request_hash, destination, currency, total, business_date, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->property, $outlet, (int)$booking['id'], $number, $key, hash('sha256', $key), 'Room ' . $row['number'], $this->business['currency'], $rate, $night, $actor]);
        $order = $this->db->id();
        $this->db->run('INSERT INTO order_lines (order_id, item_id, name, sku, kind, unit, track_stock, unit_price, unit_cost, quantity) VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, 1)',
            [$order, (int)$row['item_id'], $row['name'], $row['sku'], $row['kind'], $row['unit'], $rate, $row['cost'] === null ? null : (int)$row['cost']]);
        $this->db->run('UPDATE room_nights SET order_id = ? WHERE room_id = ? AND night = ?', [$order, (int)$row['id'], $night]);
        $closed = $this->db->one('SELECT books_closed_to FROM properties WHERE id = ? FOR SHARE', [$this->property])['books_closed_to'];
        $department = $this->books->department($outlet);
        $this->books->post($this->property, $actor, $night === $this->today || ($closed !== null && $night <= $closed) ? null : $night, 'order', $order, 'Order ' . $number, 'Room ' . $row['number'] . ', night of ' . $night,
            [[Books::GUESTS, $rate, $department], [Books::SALES, -$rate, $department]]);
    }

    private function changeStay(): string
    {
        $booking = $this->lockBooking('held', 'booked', 'in');
        $id = (int)$booking['id'];
        $in = $booking['status'] === 'in';
        $arrive = $in ? $booking['arrive'] : self::day('arrive');
        $leave = self::day('leave');
        $nights = self::nights($arrive, $leave);
        if (!$in && $arrive !== $booking['arrive'] && $arrive < $this->today || $leave < $this->today) {
            throw new Rejected('Choose days from today onwards.');
        }
        $live = $this->db->one("SELECT MAX(n.night) AS night FROM room_nights n JOIN orders o ON o.id = n.order_id WHERE n.booking_id = ? AND n.night >= ? AND o.status <> 'cancelled'", [$id, $leave])['night'];
        if ($live !== null) {
            throw new Rejected('The night of ' . (new \DateTimeImmutable($live))->format('j F') . ' is already on the bill. Ask to cancel that charge first.', 409);
        }
        $room = $this->room(positiveId('room_id'));
        $rate = (int)$booking['rate'];
        if ((int)$room['id'] !== (int)$booking['room_id']) {
            if ((int)$room['outlet_id'] !== (int)$booking['outlet_id']) {
                throw new Rejected('That room belongs to another front desk.', 409);
            }
            if ($in) {
                $this->ready($room, $id);
                $this->db->run('UPDATE rooms SET clean = 0 WHERE id = ?', [(int)$booking['room_id']]);
            }
            // Only a person who sets prices can give a different room for the old price.
            $rate = input('keep_rate', 1, false) === '1' && $this->may('rooms.manage') ? $rate : (int)$room['price'];
        }
        $this->db->run('DELETE FROM room_nights WHERE booking_id = ? AND (order_id IS NULL OR night >= ?)', [$id, $leave]);
        $kept = array_column($this->db->all('SELECT night FROM room_nights WHERE booking_id = ?', [$id]), 'night');
        $wanted = array_values(array_diff($nights, $kept));
        if ($wanted) {
            $this->take($room, $wanted, 'booking_id', $id);
        }
        $this->db->run('UPDATE bookings SET arrive = ?, `leave` = ?, room_id = ?, rate = ? WHERE id = ?', [$arrive, $leave, (int)$room['id'], $rate, $id]);
        $this->log('booking.change', $id);
        return 'stay&id=' . $id;
    }

    private function cancelBooking(): string
    {
        $booking = $this->lockBooking('held', 'booked');
        $this->db->run("UPDATE bookings SET status = 'cancelled', hold_until = NULL, end_note = ? WHERE id = ?", [input('reason', 200), (int)$booking['id']]);
        $this->db->run('DELETE FROM room_nights WHERE booking_id = ?', [(int)$booking['id']]);
        $this->log('booking.cancel', (int)$booking['id']);
        return 'stay&id=' . $booking['id'];
    }

    private function owes(int $booking): int
    {
        return (int)$this->db->one('SELECT ' . self::OWES . ' AS n FROM bookings b WHERE b.id = ?', [$booking])['n'];
    }

    private function checkOut(): string
    {
        $booking = $this->lockBooking('in');
        $id = (int)$booking['id'];
        if ($this->db->one('SELECT n.night FROM room_nights n WHERE n.booking_id = ? AND n.order_id IS NULL AND n.night < ?', [$id, $this->today])) {
            throw new Rejected('The last night is being added to the bill. Reload the page.', 409);
        }
        $owes = $this->owes($id);
        if ($owes !== 0) {
            throw new Rejected($owes > 0 ? 'The guest still owes ' . Money::format($owes, $this->business['currency']) . '. Take the payment first.' : 'The guest paid ' . Money::format(-$owes, $this->business['currency']) . ' too much. Give it back first.', 409);
        }
        if ($this->db->one("SELECT c.id FROM cancellation_requests c JOIN orders o ON o.id = c.order_id WHERE o.booking_id = ? AND c.status = 'pending'", [$id])) {
            throw new Rejected('A correction on this bill still waits for a decision.', 409);
        }
        $note = input('end_note', 200, $this->today > $booking['leave']);
        $this->db->run('DELETE FROM room_nights WHERE booking_id = ? AND order_id IS NULL', [$id]);
        $leave = max(min($booking['leave'], $this->today), (new \DateTimeImmutable($booking['arrive']))->modify('+1 day')->format('Y-m-d'));
        $this->db->run("UPDATE bookings SET status = 'out', `leave` = ?, checked_out_by = ?, checked_out_at = UTC_TIMESTAMP(), end_note = ? WHERE id = ?", [$leave, $this->actor, $note, $id]);
        $this->db->run('UPDATE rooms SET clean = 0 WHERE id = ?', [(int)$booking['room_id']]);
        $this->log('booking.check-out', $id);
        return 'rooms';
    }

    // ---- Money

    private function shift(): int
    {
        $shift = $this->db->one('SELECT id FROM till_shifts WHERE open_user_id = ? FOR UPDATE', [$this->actor]);
        return (int)($shift['id'] ?? throw new Rejected('Open your till before handling money.', 409));
    }

    private static function method(): string
    {
        $method = input('method', 20);
        return isset(Pos::METHODS[$method]) ? $method : throw new Rejected('Choose how the money was paid.');
    }

    /** Money for a guest who is not here yet, or never came, is a deposit and not a payment of the bill. */
    private function against(array $booking): string
    {
        return in_array($booking['status'], ['in', 'out'], true) ? Books::GUESTS : Books::DEPOSITS;
    }

    private function pay(): string
    {
        $key = requestKey();
        $method = self::method();
        $booking = $this->lockBooking('held', 'booked', 'in', 'out');
        $id = (int)$booking['id'];
        $currency = $this->business['currency'];
        $amount = Money::input('amount', $currency);
        $earlier = $this->db->one('SELECT p.booking_id, p.amount, p.method, r.id FROM payments p JOIN receipts r ON r.payment_id = p.id WHERE p.property_id = ? AND p.request_key = ?', [$this->property, $key]);
        if ($earlier) {
            if ((int)$earlier['booking_id'] !== $id || (int)$earlier['amount'] !== $amount || $earlier['method'] !== $method) {
                throw new Rejected('This payment was already recorded. Reload the bill.', 409);
            }
            return 'receipt&id=' . $earlier['id'];
        }
        $owes = $this->owes($id);
        $most = $owes + $this->coming($booking);
        if ($amount < 1 || $amount > $most) {
            throw new Rejected('The amount must be between 1 and ' . Money::format(max(0, $most), $currency) . ', the price of the whole stay less what is paid.');
        }
        $tendered = $method === 'cash' && input('tendered', 24, false) !== '' ? Money::input('tendered', $currency) : $amount;
        if ($tendered < $amount) {
            throw new Rejected('The cash received is less than the amount to pay.');
        }
        $reference = input('reference', 60, false);
        $this->db->run('INSERT INTO payments (property_id, booking_id, shift_id, request_key, method, amount, tendered, reference, actor_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->property, $id, $this->shift(), $key, $method, $amount, $tendered, $reference, $this->actor]);
        $payment = $this->db->id();
        $this->db->run("UPDATE bookings SET paid = paid + ?, status = IF(status = 'held', 'booked', status), hold_until = NULL WHERE id = ?", [$amount, $id]);
        $number = $this->db->next($this->property, 'receipt');
        $room = $this->db->one('SELECT number FROM rooms WHERE id = ?', [(int)$booking['room_id']])['number'];
        $department = $this->books->department((int)$booking['outlet_id']);
        $this->books->post($this->property, $this->actor, null, 'payment', $payment, sprintf('R%06d', $number), 'Room ' . $room . ', ' . $booking['guest'], [[Books::MONEY[$method], $amount, $department], [$this->against($booking), -$amount, $department]]);
        $lines = [];
        $total = 0;
        foreach ($this->charges($id) as $charge) {
            if ((int)$charge['amount'] > 0) {
                $lines[] = ['name' => (new \DateTimeImmutable($charge['business_date']))->format('j M') . ', ' . $charge['summary'], 'price' => (int)$charge['amount'], 'quantity' => 1];
                $total += (int)$charge['amount'];
            }
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone($this->business['timezone']));
        $snapshot = ['business' => $this->business['name'], 'contact' => $this->business['contact'], 'outlet' => $this->outlets[(int)$booking['outlet_id']]['name'], 'booking' => (int)$booking['number'],
            'destination' => 'Room ' . $room . ', ' . $booking['guest'], 'issued' => $now->format('Y-m-d H:i'), 'cashier' => $this->user['name'], 'currency' => $currency, 'lines' => $lines, 'total' => $total,
            'paid_before' => (int)$booking['paid'] - (int)$booking['refunded'], 'method' => Pos::METHODS[$method], 'reference' => $reference, 'amount' => $amount, 'tendered' => $tendered, 'balance' => $owes - $amount];
        $this->db->run('INSERT INTO receipts (property_id, number, booking_id, payment_id, snapshot, prints) VALUES (?, ?, ?, ?, ?, 1)', [$this->property, $number, $id, $payment, json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
        $receipt = $this->db->id();
        $this->print = [$receipt, 'original'];
        $this->log('payment.collect', $payment);
        return 'receipt&id=' . $receipt;
    }

    private function refund(): string
    {
        $key = requestKey();
        $method = self::method();
        $booking = $this->lockBooking('booked', 'in', 'out', 'cancelled');
        $id = (int)$booking['id'];
        if ($this->db->one('SELECT id FROM refunds WHERE property_id = ? AND request_key = ? AND booking_id = ?', [$this->property, $key, $id])) {
            return 'stay&id=' . $id;
        }
        $due = max(0, -$this->owes($id));
        $amount = Money::input('amount', $this->business['currency']);
        if ($amount < 1 || $amount > $due) {
            throw new Rejected('At most ' . Money::format($due, $this->business['currency']) . ' can go back to this guest.', 409);
        }
        $this->db->run('INSERT INTO refunds (property_id, booking_id, shift_id, request_key, method, amount, reference, actor_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->property, $id, $method === 'cash' ? $this->shift() : null, $key, $method, $amount, input('reference', 60, false), $this->actor]);
        $refund = $this->db->id();
        $this->db->run('UPDATE bookings SET refunded = refunded + ? WHERE id = ?', [$amount, $id]);
        $department = $this->books->department((int)$booking['outlet_id']);
        $this->books->post($this->property, $this->actor, null, 'refund', $refund, 'Booking ' . $booking['number'], 'Money given back to ' . $booking['guest'], [[Books::MONEY[$method], -$amount, $department], [$this->against($booking), $amount, $department]]);
        $this->log('refund.execute', $refund);
        return 'stay&id=' . $id;
    }

    /** The hotel keeps what is left of the deposit after a cancellation. It becomes income. */
    private function keepDeposit(): string
    {
        $booking = $this->lockBooking('cancelled');
        $id = (int)$booking['id'];
        $left = (int)$booking['paid'] - (int)$booking['refunded'] - (int)$booking['kept'];
        if ($left < 1) {
            throw new Rejected('There is no deposit left on this booking.', 409);
        }
        $this->db->run('UPDATE bookings SET kept = kept + ? WHERE id = ?', [$left, $id]);
        $department = $this->books->department((int)$booking['outlet_id']);
        $this->books->post($this->property, $this->actor, null, 'deposit', $id, 'Booking ' . $booking['number'], 'Deposit kept: ' . input('reason', 150), [[Books::DEPOSITS, $left, $department], [Books::SALES, -$left, $department]]);
        $this->log('booking.keep-deposit', $id);
        return 'stay&id=' . $id;
    }

    // ---- Rooms

    private function markRoom(): string
    {
        $room = $this->room(positiveId('room_id'));
        $clean = (int)(input('clean', 1) === '1');
        $this->db->run('UPDATE rooms SET clean = ? WHERE id = ?', [$clean, (int)$room['id']]);
        $this->log($clean ? 'room.clean' : 'room.dirty', (int)$room['id']);
        return 'rooms';
    }

    private function saveType(): string
    {
        $id = input('type_id', 10, false) === '' ? 0 : positiveId('type_id');
        $name = input('name', 80);
        $price = Money::input('price', $this->business['currency']);
        $sleeps = self::count('sleeps', 1, 20);
        if ($price < 1) {
            throw new Rejected('Enter the price for one night.');
        }
        if ($id) {
            $type = $this->db->one('SELECT t.*, i.price FROM room_types t JOIN catalog_items i ON i.id = t.item_id WHERE t.id = ? AND t.property_id = ? FOR UPDATE', [$id, $this->property]);
            if (!$type) {
                throw new Rejected('Room type not found.', 404);
            }
            $item = (int)$type['item_id'];
            $this->db->run('UPDATE room_types SET sleeps = ? WHERE id = ?', [$sleeps, $id]);
            $this->db->run('UPDATE catalog_items SET name = ?, price = ? WHERE id = ?', [$name, $price, $item]);
            $changed = (int)$type['price'] !== $price;
        } else {
            $outlet = positiveId('outlet_id');
            if (!isset($this->outlets[$outlet])) {
                throw new Rejected('Choose the front desk that sells these rooms.', 403);
            }
            $this->db->run("INSERT INTO catalog_categories (property_id, name, icon) VALUES (?, 'Accommodation', 'bed') ON DUPLICATE KEY UPDATE name = name", [$this->property]);
            $category = (int)$this->db->one("SELECT id FROM catalog_categories WHERE property_id = ? AND name = 'Accommodation'", [$this->property])['id'];
            $this->db->run("INSERT INTO catalog_items (property_id, category_id, kind, name, unit, price, created_by, decided_by) VALUES (?, ?, 'service', ?, 'night', ?, ?, ?)", [$this->property, $category, $name, $price, $this->actor, $this->actor]);
            $item = $this->db->id();
            $this->db->run('INSERT INTO room_types (property_id, outlet_id, item_id, sleeps) VALUES (?, ?, ?, ?)', [$this->property, $outlet, $item, $sleeps]);
            $id = $this->db->id();
            $changed = true;
        }
        if ($changed) {
            $this->db->run('INSERT INTO catalog_prices (item_id, price, actor_id) VALUES (?, ?, ?)', [$item, $price, $this->actor]);
        }
        $this->log('room.type', $id);
        return 'roomsetup';
    }

    private function saveRoom(): string
    {
        $type = positiveId('type_id');
        if (!$this->db->one('SELECT id FROM room_types WHERE id = ? AND property_id = ?', [$type, $this->property])) {
            throw new Rejected('Choose the kind of room.');
        }
        $floor = input('floor', 40, false);
        if (input('room_id', 10, false) === '') {
            // Several rooms at once: 101 102 103, or 101-110.
            $numbers = [];
            foreach (preg_split('/[\s,]+/', input('numbers', 400), -1, PREG_SPLIT_NO_EMPTY) as $part) {
                if (preg_match('/^([0-9]{1,5})-([0-9]{1,5})$/D', $part, $range) && (int)$range[2] >= (int)$range[1] && (int)$range[2] - (int)$range[1] < 100) {
                    array_push($numbers, ...array_map('strval', range((int)$range[1], (int)$range[2])));
                } else {
                    $numbers[] = $part;
                }
            }
            $numbers = array_unique($numbers);
            if (!$numbers || count($numbers) > 100 || max(array_map('mb_strlen', $numbers)) > 20) {
                throw new Rejected('Enter up to 100 room numbers.');
            }
            foreach ($numbers as $number) {
                $this->db->run('INSERT INTO rooms (property_id, type_id, number, floor, created_on) VALUES (?, ?, ?, ?, ?)', [$this->property, $type, $number, $floor, $this->today]);
                $this->log('room.create', $this->db->id());
            }
            return 'roomsetup';
        }
        $id = positiveId('room_id');
        $room = $this->db->one('SELECT r.*, t.outlet_id FROM rooms r JOIN room_types t ON t.id = r.type_id WHERE r.id = ? AND r.property_id = ? FOR UPDATE OF r', [$id, $this->property]);
        if (!$room) {
            throw new Rejected('Room not found.', 404);
        }
        $used = (bool)$this->db->one("SELECT id FROM bookings WHERE room_id = ? AND status IN ('held', 'booked', 'in') LIMIT 1", [$id]);
        $inUse = input('in_use', 1, false) === '1';
        if ($used && (!$inUse || $type !== (int)$room['type_id'])) {
            throw new Rejected('This room has a guest or bookings. Move them to another room first.', 409);
        }
        $this->db->run('UPDATE rooms SET type_id = ?, number = ?, floor = ?, retired_on = ? WHERE id = ?', [$type, input('number', 20), $floor, $inUse ? null : ($room['retired_on'] ?? $this->today), $id]);
        $this->log('room.save', $id);
        return 'roomsetup';
    }

    private function closeRoom(): string
    {
        $room = $this->room(positiveId('room_id'));
        $from = self::day('from');
        if ($from < $this->today) {
            throw new Rejected('Choose days from today onwards.');
        }
        $nights = self::nights($from, self::day('to'));
        $this->db->run('INSERT INTO room_closures (room_id, reason, created_by) VALUES (?, ?, ?)', [(int)$room['id'], input('reason', 100), $this->actor]);
        $closure = $this->db->id();
        $this->take($room, $nights, 'closure_id', $closure);
        $this->log('room.close', $closure);
        return 'roomsetup';
    }

    private function openRoom(): string
    {
        $closure = positiveId('closure_id');
        if (!$this->db->one('SELECT c.id FROM room_closures c JOIN rooms r ON r.id = c.room_id WHERE c.id = ? AND r.property_id = ? FOR UPDATE', [$closure, $this->property])) {
            throw new Rejected('That repair was not found.', 404);
        }
        // Past nights stay, so that occupancy reports keep showing the room was closed.
        $this->db->run('DELETE FROM room_nights WHERE closure_id = ? AND night >= ?', [$closure, $this->today]);
        $this->log('room.open', $closure);
        return 'roomsetup';
    }

    public function closures(): array
    {
        return $this->db->all('SELECT c.*, r.number, MIN(n.night) AS first, MAX(n.night) AS last FROM room_closures c JOIN rooms r ON r.id = c.room_id JOIN room_nights n ON n.closure_id = c.id
            WHERE r.property_id = ? AND n.night >= ? GROUP BY c.id, r.number ORDER BY first', [$this->property, $this->today]);
    }
}
