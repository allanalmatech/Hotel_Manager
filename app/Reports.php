<?php
declare(strict_types=1);

namespace Hms;

/**
 * Builds every report as one table: columns, rows, a period and notes. The page, the print-out, the PDF and the
 * spreadsheet all come from the same table, so they always agree. Amounts are whole minor units until text().
 */
final class Reports
{
    /** Name, what it is for, permission, icon, and which filters apply. */
    public const ALL = [
        'daily' => ['Business report', 'One page for the owner', 'reports.view', 'chart', []],
        'services' => ['Services and items', 'What sold and what it earned', 'reports.view', 'tag', ['categories']],
        'tills' => ['Tills', 'Counts, short and over', 'reports.view', 'till', []],
        'cancelled' => ['Cancelled orders', 'Who asked and who agreed', 'reports.view', 'cancel', []],
        'rooms' => ['Rooms', 'How full the hotel was', 'reports.view', 'bed', []],
        'expenses' => ['Expenses', 'What was spent, and on what', 'ledgers.view', 'cash', ['department']],
        'ledger' => ['Cash book and ledgers', 'Every movement, with a balance', 'ledgers.view', 'book', ['account', 'department']],
        'profit' => ['Profit and loss', 'Money earned less costs', 'ledgers.view', 'trend', ['department']],
        'balance' => ['Balance sheet', 'What the hotel owns and owes', 'ledgers.view', 'bank', []],
        'trial' => ['Trial balance', 'For the accountant', 'ledgers.view', 'list', []],
    ];
    private const MAX_ROWS = 5000;

    private Db $db;
    private array $user;
    private array $business;
    private array $outlets;
    private int $property;

    public function __construct(Db $db, array $user, array $business, array $outlets)
    {
        $this->db = $db;
        $this->user = $user;
        $this->business = $business;
        $this->outlets = array_column($outlets, null, 'id');
        $this->property = (int)$user['property_id'];
    }

    public function available(): array
    {
        return array_filter(self::ALL, fn(array $report): bool => Platform::allows($this->user, $report[2], $this->property));
    }

    /** @param array{from:string,to:string,account:int,department:int,categories:int[]} $filter */
    public function make(string $name, array $filter): array
    {
        if (!isset($this->available()[$name])) {
            throw new Rejected('You do not have permission for this report.', 403);
        }
        $report = $this->$name($filter) + ['title' => self::ALL[$name][0], 'notes' => []];
        if (count($report['rows']) > self::MAX_ROWS) {
            throw new Rejected('That is too much for one report. Choose a shorter period.');
        }
        $day = static fn(string $date): string => (new \DateTimeImmutable($date))->format('j F Y');
        $report['period'] ??= $filter['from'] === $filter['to'] ? $day($filter['to']) : $day($filter['from']) . ' to ' . $day($filter['to']);
        return $report;
    }

    /** Turns amounts into text. */
    public function text(array $report, bool $plain = false): array
    {
        foreach ($report['rows'] as &$row) {
            $row['cells'] = array_map(function ($cell) use ($plain): string {
                if (!is_int($cell)) {
                    return (string)$cell;
                }
                return $plain ? Money::plain($cell, $this->business['currency']) : substr(Money::format($cell, $this->business['currency']), 4);
            }, $row['cells']);
        }
        return $report;
    }

    public function csv(array $report): string
    {
        $out = fopen('php://temp', 'r+');
        // Text that a spreadsheet would run as a formula is kept as text.
        $safe = static fn(string $cell): string => preg_match('/^[=+\-@\t\r]/', $cell) && !is_numeric($cell) ? "'" . $cell : $cell;
        $write = static function (array $cells) use ($out, $safe): void { fputcsv($out, array_map($safe, $cells), ',', '"', ''); };
        $write([$this->business['name']]);
        $write([$report['title'], $report['period'], $this->business['currency']]);
        $write([]);
        $write(array_column($report['columns'], 0));
        foreach ($this->text($report, true)['rows'] as $row) {
            $write($row['cells']);
        }
        rewind($out);
        return "\xEF\xBB\xBF" . stream_get_contents($out);
    }

    private static function row(array $cells, string $style = ''): array
    {
        return ['cells' => $cells, 'style' => $style];
    }

    /** SQL and arguments limiting a table with outlet_id to the person's outlets. */
    private function inOutlets(string $table): array
    {
        $ids = array_map('intval', array_keys($this->outlets));
        return $ids ? ["$table.property_id = ? AND $table.outlet_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', [$this->property, ...$ids]] : ['1 = 0', []];
    }

    /** First and last moment of the period in UTC, for records that store a time. */
    private function moments(array $filter): array
    {
        $zone = new \DateTimeZone($this->business['timezone']);
        $utc = new \DateTimeZone('UTC');
        return [(new \DateTimeImmutable($filter['from'], $zone))->setTimezone($utc)->format('Y-m-d H:i:s'),
            (new \DateTimeImmutable($filter['to'], $zone))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s')];
    }

    private function local(string $utc, string $format = 'j M, H:i'): string
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($this->business['timezone']))->format($format);
    }

    private function sold(string $from, string $to, array $categories = []): array
    {
        [$scope, $args] = $this->inOutlets('o');
        $left = '(CAST(l.quantity AS SIGNED) - CAST(l.cancelled_quantity AS SIGNED))';
        $only = $categories ? ' AND i.category_id IN (' . implode(',', array_fill(0, count($categories), '?')) . ')' : '';
        return $this->db->all("SELECT l.item_id, MAX(l.name) AS name, c.name AS category, SUM($left) AS quantity, SUM($left * l.unit_price) AS sales,
            SUM($left * COALESCE(l.unit_cost, 0)) AS cost, SUM(l.unit_cost IS NULL AND $left > 0) AS unknown
            FROM order_lines l JOIN orders o ON o.id = l.order_id JOIN catalog_items i ON i.id = l.item_id JOIN catalog_categories c ON c.id = i.category_id
            WHERE $scope AND o.business_date BETWEEN ? AND ?$only GROUP BY l.item_id, c.name HAVING quantity > 0 ORDER BY c.name, sales DESC", [...$args, $from, $to, ...$categories]);
    }

    private static function change(int $now, int $before): string
    {
        if ($before === 0) {
            return $now === 0 ? 'Same' : 'New';
        }
        $percent = (int)round(($now - $before) * 100 / $before);
        return $percent === 0 ? 'Same' : abs($percent) . '% ' . ($percent > 0 ? 'more' : 'less');
    }

    private function services(array $filter): array
    {
        $from = new \DateTimeImmutable($filter['from']);
        $days = (int)$from->diff(new \DateTimeImmutable($filter['to']))->days + 1;
        $earlier = array_column($this->sold($from->modify("-$days days")->format('Y-m-d'), $from->modify('-1 day')->format('Y-m-d'), $filter['categories']), 'sales', 'item_id');
        $rows = [];
        $category = '';
        $total = [0, 0, 0];
        $unknown = false;
        foreach ($this->sold($filter['from'], $filter['to'], $filter['categories']) as $line) {
            if ($line['category'] !== $category) {
                $category = $line['category'];
                $rows[] = self::row([$category, '', '', '', '', ''], 'head');
            }
            [$sales, $cost] = [(int)$line['sales'], (int)$line['cost']];
            $known = !(int)$line['unknown'];
            $unknown = $unknown || !$known;
            $rows[] = self::row([$line['name'], (string)$line['quantity'], $sales, $known ? $cost : 'Not known', $known ? $sales - $cost : 'Not known', self::change($sales, (int)($earlier[$line['item_id']] ?? 0))]);
            $total = [$total[0] + (int)$line['quantity'], $total[1] + $sales, $total[2] + $cost];
        }
        if ($rows) {
            $rows[] = self::row(['Total', (string)$total[0], $total[1], $unknown ? 'Not known' : $total[2], $unknown ? 'Not known' : $total[1] - $total[2], self::change($total[1], array_sum(array_map('intval', $earlier)))], 'sum');
        }
        return ['columns' => [['Item', false], ['Sold', true], ['Earned', true], ['Cost', true], ['Left over', true], ['Against the time before', true]], 'rows' => $rows,
            'notes' => ['Earned is after cancellations, whether or not the bill is paid yet. Cost is the cost price of each item. Wages, rent and other expenses are not taken off here.',
                'The last column compares with the ' . ($days === 1 ? 'day' : $days . ' days') . ' before.']];
    }

    /** Occupancy for each day, or for each month of a long period. Nights still to come are left out. */
    private function rooms(array $filter): array
    {
        [$scope, $args] = $this->inOutlets('t');
        $today = (new \DateTimeImmutable('now', new \DateTimeZone($this->business['timezone'])))->format('Y-m-d');
        $to = min($filter['to'], $today);
        $rooms = $this->db->all("SELECT r.created_on, r.retired_on FROM rooms r JOIN room_types t ON t.id = r.type_id WHERE $scope", $args);
        $nights = array_column($this->db->all("SELECT n.night, SUM(n.closure_id IS NOT NULL) AS closed, COALESCE(SUM(o.status <> 'cancelled'), 0) AS used, COALESCE(SUM(CAST(o.total AS SIGNED) - CAST(o.cancelled_total AS SIGNED)), 0) AS earned
            FROM room_nights n JOIN rooms r ON r.id = n.room_id JOIN room_types t ON t.id = r.type_id LEFT JOIN orders o ON o.id = n.order_id WHERE $scope AND n.night BETWEEN ? AND ? GROUP BY n.night", [...$args, $filter['from'], $to]), null, 'night');
        $long = (new \DateTimeImmutable($filter['from']))->diff(new \DateTimeImmutable($filter['to']))->days > 62;
        $sums = [];
        $total = [0, 0, 0];
        for ($day = new \DateTimeImmutable($filter['from']); $rooms && $day->format('Y-m-d') <= $to; $day = $day->modify('+1 day')) {
            $date = $day->format('Y-m-d');
            $night = $nights[$date] ?? ['closed' => 0, 'used' => 0, 'earned' => 0];
            $there = count(array_filter($rooms, static fn(array $room): bool => $room['created_on'] <= $date && ($room['retired_on'] === null || $room['retired_on'] > $date)));
            if (!$there && !isset($nights[$date])) {
                continue; // Before the first room was set up.
            }
            $add = [max(0, $there - (int)$night['closed']), (int)$night['used'], (int)$night['earned']];
            $name = $day->format($long ? 'F Y' : 'j M Y');
            foreach ($add as $index => $value) {
                $sums[$name][$index] = ($sums[$name][$index] ?? 0) + $value;
                $total[$index] += $value;
            }
        }
        $line = static fn(string $name, array $sum, string $style = ''): array => self::row([$name, (string)$sum[0], (string)$sum[1], $sum[0] ? round($sum[1] * 100 / $sum[0]) . '%' : 'None open', $sum[2],
            $sum[1] ? intdiv($sum[2], $sum[1]) : '', $sum[0] ? intdiv($sum[2], $sum[0]) : ''], $style);
        $rows = [];
        foreach ($sums as $name => $sum) {
            $rows[] = $line((string)$name, $sum);
        }
        if ($rows) {
            $rows[] = $line('Total', $total, 'sum');
        }
        return ['columns' => [[$long ? 'Month' : 'Night', false], ['Rooms to sell', true], ['Sold', true], ['Full', true], ['Earned', true], ['Each sold room', true], ['Each room there was', true]], 'rows' => $rows,
            'notes' => ['Rooms closed for repair are not counted as rooms to sell. A night counts once it is on a bill, which for guests who stay on is the next morning.', 'Meals and other services on room bills are not included.']];
    }

    private function tills(array $filter): array
    {
        [$scope, $args] = $this->inOutlets('s');
        $rows = [];
        $total = [0, 0];
        foreach ($this->db->all("SELECT s.*, o.name AS outlet, u.name AS staff FROM till_shifts s JOIN outlets o ON o.id = s.outlet_id JOIN users u ON u.id = s.user_id
            WHERE $scope AND s.closed_at >= ? AND s.closed_at < ? ORDER BY s.closed_at", [...$args, ...$this->moments($filter)]) as $shift) {
            [$expected, $counted] = [(int)$shift['expected_cash'], (int)$shift['counted_cash']];
            $rows[] = self::row([$this->local($shift['closed_at']), $shift['staff'] . ', ' . $shift['outlet'], $expected, $counted, $counted - $expected, $shift['note']]);
            $total = [$total[0] + $expected, $total[1] + $counted];
        }
        if ($rows) {
            $rows[] = self::row(['Total', '', $total[0], $total[1], $total[1] - $total[0], ''], 'sum');
        }
        return ['columns' => [['Closed', false], ['Who', false], ['Should be there', true], ['Counted', true], ['Difference', true], ['Note', false]], 'rows' => $rows,
            'notes' => ['Cash only. A minus sign means money was missing. Tills that are still open are not listed.']];
    }

    private function cancelled(array $filter): array
    {
        [$scope, $args] = $this->inOutlets('o');
        $rows = [];
        $sum = 0;
        foreach ($this->db->all("SELECT r.*, o.number, u.name AS asker, d.name AS decider, SUM(x.quantity * l.unit_price) AS value,
            GROUP_CONCAT(CONCAT(x.quantity, ' ', l.name) ORDER BY l.id SEPARATOR ', ') AS items FROM cancellation_requests r JOIN orders o ON o.id = r.order_id
            JOIN cancellation_lines x ON x.request_id = r.id JOIN order_lines l ON l.id = x.order_line_id JOIN users u ON u.id = r.requested_by LEFT JOIN users d ON d.id = r.decided_by
            WHERE $scope AND r.requested_at >= ? AND r.requested_at < ? GROUP BY r.id ORDER BY r.id", [...$args, ...$this->moments($filter)]) as $request) {
            $rows[] = self::row([$this->local($request['requested_at']), 'Order ' . $request['number'] . ': ' . $request['items'], $request['reason'], $request['asker'],
                ['pending' => 'Waiting', 'approved' => 'Agreed by ', 'rejected' => 'Refused by '][$request['status']] . ($request['decider'] ?? ''), (int)$request['value']]);
            $sum += $request['status'] === 'approved' ? (int)$request['value'] : 0;
        }
        if ($rows) {
            $rows[] = self::row(['Total agreed', '', '', '', '', $sum], 'sum');
        }
        return ['columns' => [['Asked', false], ['What', false], ['Why', false], ['Asked by', false], ['Decision', false], ['Value', true]], 'rows' => $rows];
    }

    private function expenses(array $filter): array
    {
        $rows = [];
        $sum = 0;
        $byCategory = [];
        foreach ($this->db->all("SELECT x.*, a.name AS category, d.name AS department, u.name AS staff, r.name AS reviewer FROM expenses x JOIN accounts a ON a.id = x.account_id
            JOIN users u ON u.id = x.created_by LEFT JOIN users r ON r.id = x.decided_by LEFT JOIN departments d ON d.id = x.department_id
            WHERE x.property_id = ? AND x.expense_date BETWEEN ? AND ? AND x.status IN ('approved', 'paid')" . ($filter['department'] ? ' AND x.department_id = ?' : '') . ' ORDER BY x.expense_date, x.id',
            $filter['department'] ? [$this->property, $filter['from'], $filter['to'], $filter['department']] : [$this->property, $filter['from'], $filter['to']]) as $expense) {
            $amount = (int)$expense['amount'];
            $rows[] = self::row([(new \DateTimeImmutable($expense['expense_date']))->format('j M Y'), $expense['detail'] . ($expense['supplier'] === '' ? '' : ', ' . $expense['supplier']), $expense['category'],
                $expense['department'] ?? 'Whole hotel', $expense['staff'] . ($expense['reviewer'] === $expense['staff'] ? '' : ', agreed by ' . $expense['reviewer']), $expense['status'] === 'paid' ? Pos::METHODS[$expense['method']] : 'Not paid yet', $amount]);
            $sum += $amount;
            $byCategory[$expense['category']] = ($byCategory[$expense['category']] ?? 0) + $amount;
        }
        if ($rows) {
            $rows[] = self::row(['Total', '', '', '', '', '', $sum], 'sum');
            $rows[] = self::row(['By category', '', '', '', '', '', ''], 'head');
            arsort($byCategory);
            foreach ($byCategory as $name => $amount) {
                $rows[] = self::row(['', (string)$name, '', '', '', '', $amount]);
            }
        }
        return ['columns' => [['Date', false], ['What for', false], ['Category', false], ['Department', false], ['Who', false], ['Paid', false], ['Amount', true]], 'rows' => $rows,
            'notes' => ['Agreed expenses only. Refused and corrected expenses are left out. Goods bought for selling are listed here, but in profit and loss they count when they are sold.']];
    }

    /** Sum of each account between two dates. A null start means from the beginning. */
    private function sums(?string $from, string $to, int $department = 0): array
    {
        $args = [$to];
        $sql = 'e.entry_date <= ?';
        if ($from !== null) {
            $sql .= ' AND e.entry_date >= ?';
            $args[] = $from;
        }
        if ($department) {
            $sql .= ' AND l.department_id = ?';
            $args[] = $department;
        }
        $rows = $this->db->all("SELECT a.id, a.code, a.name, a.kind, COALESCE(t.amount, 0) AS amount FROM accounts a LEFT JOIN
            (SELECT l.account_id, SUM(l.amount) AS amount FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id WHERE $sql AND e.property_id = ? GROUP BY l.account_id) t ON t.account_id = a.id
            WHERE a.property_id = ? ORDER BY a.code", [...$args, $this->property, $this->property]);
        return array_map(static fn(array $row): array => ['amount' => (int)$row['amount']] + $row, $rows);
    }

    private function ledger(array $filter): array
    {
        $account = $this->db->one('SELECT * FROM accounts WHERE property_id = ? AND ' . ($filter['account'] ? 'id = ?' : 'code = ?'), [$this->property, $filter['account'] ?: Books::CASH]);
        if (!$account) {
            throw new Rejected('Ledger not found.', 404);
        }
        $money = in_array($account['code'], Books::MONEY, true);
        // Debts, income and the owner account grow on the credit side. Show growth as a plus.
        $sign = in_array($account['kind'], ['asset', 'expense'], true) ? 1 : -1;
        $before = 0;
        foreach ($this->sums(null, (new \DateTimeImmutable($filter['from']))->modify('-1 day')->format('Y-m-d'), $filter['department']) as $sum) {
            $before = (int)$sum['id'] === (int)$account['id'] ? $sum['amount'] : $before;
        }
        $args = [$this->property, (int)$account['id'], $filter['from'], $filter['to']];
        if ($filter['department']) {
            $args[] = $filter['department'];
        }
        $rows = [self::row(['', 'Brought forward', '', '', '', '', $sign * $before], 'sum')];
        $balance = $before;
        $in = $out = 0;
        foreach ($this->db->all('SELECT e.entry_date, e.document, e.detail, u.name AS staff, SUM(l.amount) AS amount FROM journal_entries e JOIN journal_lines l ON l.entry_id = e.id JOIN users u ON u.id = e.actor_id
            WHERE e.property_id = ? AND l.account_id = ? AND e.entry_date BETWEEN ? AND ?' . ($filter['department'] ? ' AND l.department_id = ?' : '') . ' GROUP BY e.id, u.name ORDER BY e.entry_date, e.id LIMIT ' . (self::MAX_ROWS + 1), $args) as $entry) {
            $amount = (int)$entry['amount'];
            $balance += $amount;
            $in += max(0, $amount);
            $out += max(0, -$amount);
            $rows[] = self::row([(new \DateTimeImmutable($entry['entry_date']))->format('j M Y'), $entry['detail'], $entry['document'], $entry['staff'], $amount > 0 ? $amount : '', $amount < 0 ? -$amount : '', $sign * $balance]);
        }
        $rows[] = self::row(['Total', '', '', '', $in, $out, $sign * $balance], 'sum');
        return ['title' => $account['code'] === Books::CASH ? 'Cash book' : $account['name'] . ' ledger', 'rows' => $rows,
            'columns' => [['Date', false], ['Details', false], ['Document', false], ['Entered by', false], [$money ? 'Money in' : 'Debit', true], [$money ? 'Money out' : 'Credit', true], ['Balance', true]],
            'notes' => ['Every line comes from a sale, payment, stock change, expense or money move. Nothing here is typed by hand.']];
    }

    private function profit(array $filter): array
    {
        $rows = [];
        $sales = $goods = $costs = 0;
        $spending = [];
        foreach ($this->sums($filter['from'], $filter['to'], $filter['department']) as $sum) {
            if ($sum['kind'] === 'income') {
                $sales -= $sum['amount'];
            } elseif (in_array($sum['code'], [Books::GOODS_SOLD, Books::STOCK_LOST], true)) {
                $goods += $sum['amount'];
                $spending['goods'][] = self::row([$sum['name'], $sum['amount']]);
            } elseif ($sum['kind'] === 'expense' && $sum['amount'] !== 0) {
                $costs += $sum['amount'];
                $spending['costs'][] = self::row([$sum['name'], $sum['amount']]);
            }
        }
        if (!$filter['department']) {
            foreach ($this->db->all("SELECT d.name, -SUM(l.amount) AS amount FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id JOIN accounts a ON a.id = l.account_id JOIN departments d ON d.id = l.department_id
                WHERE e.property_id = ? AND a.kind = 'income' AND e.entry_date BETWEEN ? AND ? GROUP BY d.id, d.name ORDER BY amount DESC", [$this->property, $filter['from'], $filter['to']]) as $line) {
                $rows[] = self::row([$line['name'], (int)$line['amount']]);
            }
        }
        return ['columns' => [['', false], [$this->business['currency'], true]], 'rows' => [self::row(['Money earned', ''], 'head'), ...$rows, self::row(['Sales', $sales], 'sum'),
            self::row(['Cost of what was sold', ''], 'head'), ...($spending['goods'] ?? []), self::row(['Left after goods', $sales - $goods], 'sum'),
            self::row(['Running costs', ''], 'head'), ...($spending['costs'] ?? []), self::row(['Total running costs', $costs], 'sum'),
            self::row([$sales - $goods - $costs < 0 ? 'Loss' : 'Profit', $sales - $goods - $costs], 'sum')],
            'notes' => ['Sales count on the day of the order, even if the guest pays later. Expenses count on their own date once they are agreed, even if they are paid later.',
                'Items without a cost price count as having no cost, so add cost prices to see the true profit.']];
    }

    private function balance(array $filter): array
    {
        $parts = ['asset' => [], 'liability' => [], 'equity' => []];
        $total = ['asset' => 0, 'liability' => 0, 'equity' => 0];
        $result = 0;
        foreach ($this->sums(null, $filter['to']) as $sum) {
            if (!isset($parts[$sum['kind']])) {
                $result -= $sum['amount'];
                continue;
            }
            $amount = $sum['kind'] === 'asset' ? $sum['amount'] : -$sum['amount'];
            $total[$sum['kind']] += $amount;
            if ($amount !== 0) {
                $parts[$sum['kind']][] = self::row([$sum['code'] === Books::STOCK_BOUGHT ? 'Stock received and not yet paid for' : $sum['name'], $amount]);
            }
        }
        $total['equity'] += $result;
        return ['period' => 'On ' . (new \DateTimeImmutable($filter['to']))->format('j F Y'), 'columns' => [['', false], [$this->business['currency'], true]], 'rows' => [
            self::row(['What the hotel owns', ''], 'head'), ...$parts['asset'], self::row(['Total owned', $total['asset']], 'sum'),
            self::row(['What the hotel owes', ''], 'head'), ...$parts['liability'], self::row(['Total owed', $total['liability']], 'sum'),
            self::row(["Owner's share", ''], 'head'), ...$parts['equity'], self::row(['Profit so far', $result]), self::row(["Total owner's share", $total['equity']], 'sum'),
            self::row(['Owed and owner together', $total['liability'] + $total['equity']], 'sum')],
            'notes' => ['Total owned always equals what is owed and the owner\'s share together. Buildings, equipment and loans are not recorded in this system yet.']];
    }

    private function trial(array $filter): array
    {
        $rows = [];
        $debit = $credit = 0;
        foreach ($this->sums(null, $filter['to']) as $sum) {
            if ($sum['amount'] === 0) {
                continue;
            }
            $rows[] = self::row([$sum['code'], $sum['name'], $sum['amount'] > 0 ? $sum['amount'] : '', $sum['amount'] < 0 ? -$sum['amount'] : '']);
            $debit += max(0, $sum['amount']);
            $credit += max(0, -$sum['amount']);
        }
        $rows[] = self::row(['', 'Total', $debit, $credit], 'sum');
        return ['period' => 'On ' . (new \DateTimeImmutable($filter['to']))->format('j F Y'), 'columns' => [['Code', false], ['Account', false], ['Debit', true], ['Credit', true]], 'rows' => $rows];
    }

    /** One page: sales, money received, tills, cancellations and, for people who may see the books, spending and balances. */
    private function daily(array $filter): array
    {
        $rows = [self::row(['Sales', '', ''], 'head')];
        $byCategory = [];
        $sales = 0;
        foreach ($this->sold($filter['from'], $filter['to']) as $line) {
            $byCategory[$line['category']] = [($byCategory[$line['category']][0] ?? 0) + (int)$line['quantity'], ($byCategory[$line['category']][1] ?? 0) + (int)$line['sales']];
            $sales += (int)$line['sales'];
        }
        foreach ($byCategory as $name => [$quantity, $value]) {
            $rows[] = self::row([(string)$name, $quantity . ' sold', $value]);
        }
        $rows[] = self::row(['Total sales', '', $sales], 'sum');

        [$scope, $args] = $this->inOutlets('o');
        $moments = $this->moments($filter);
        $places = strtr($scope, ['o.outlet_id' => 't.id', 'o.property_id' => 't.property_id']);
        $source = static fn(string $row): string => "LEFT JOIN orders o ON o.id = $row.order_id LEFT JOIN bookings b ON b.id = $row.booking_id JOIN outlets t ON t.id = COALESCE(o.outlet_id, b.outlet_id)";
        $rows[] = self::row(['Money received from guests', '', ''], 'head');
        $received = 0;
        foreach ($this->db->all("SELECT t.method, SUM(t.amount) AS amount, SUM(t.amount > 0) AS n FROM (
            SELECT p.method, CAST(p.amount AS SIGNED) AS amount FROM payments p {$source('p')} WHERE $places AND p.created_at >= ? AND p.created_at < ?
            UNION ALL SELECT f.method, -CAST(f.amount AS SIGNED) FROM refunds f {$source('f')} WHERE $places AND f.created_at >= ? AND f.created_at < ?) t GROUP BY t.method ORDER BY t.method",
            [...$args, ...$moments, ...$args, ...$moments]) as $line) {
            $rows[] = self::row([Pos::METHODS[$line['method']], $line['n'] . ((int)$line['n'] === 1 ? ' payment' : ' payments'), (int)$line['amount']]);
            $received += (int)$line['amount'];
        }
        $rows[] = self::row(['Total after refunds', '', $received], 'sum');

        $rows[] = self::row(['Things to know', '', ''], 'head');
        $tills = $this->tills($filter)['rows'];
        $gap = $tills ? end($tills)['cells'][4] : 0;
        $rows[] = self::row(['Till differences', count($tills) > 1 ? (count($tills) - 1) . ' closed' : 'None closed', $gap]);
        $cancelled = $this->cancelled($filter)['rows'];
        $rows[] = self::row(['Cancellations agreed', $cancelled ? (count($cancelled) - 1) . ' asked for' : 'None asked for', $cancelled ? end($cancelled)['cells'][5] : 0]);
        $unpaid = (int)$this->db->one("SELECT COALESCE(SUM(CAST(o.total AS SIGNED) - CAST(o.cancelled_total AS SIGNED) - CAST(o.paid AS SIGNED) + CAST(o.refunded AS SIGNED)), 0) AS n FROM orders o WHERE $scope AND o.booking_id IS NULL AND o.business_date BETWEEN ? AND ?", [...$args, $filter['from'], $filter['to']])['n'];
        $rows[] = self::row(['Still to be paid on these sales', 'Without room bills', $unpaid]);
        [$scope, $args] = $this->inOutlets('b');
        $bills = $this->db->one("SELECT COUNT(*) AS n, COALESCE(SUM((SELECT COALESCE(SUM(CAST(o.total AS SIGNED) - CAST(o.cancelled_total AS SIGNED)), 0) FROM orders o WHERE o.booking_id = b.id) - CAST(b.paid AS SIGNED) + CAST(b.refunded AS SIGNED)), 0) AS owed
            FROM bookings b WHERE $scope AND b.status = 'in'", $args);
        if ((int)$bills['n']) {
            $rows[] = self::row(['Owed on open room bills now', $bills['n'] . ((int)$bills['n'] === 1 ? ' room' : ' rooms'), (int)$bills['owed']]);
        }

        if (Platform::allows($this->user, 'ledgers.view', $this->property)) {
            $profit = $this->profit($filter)['rows'];
            $rows[] = self::row(['Costs and result', '', ''], 'head');
            foreach ($profit as $line) {
                if ($line['cells'][0] === 'Left after goods') {
                    $rows[] = self::row(['Left after goods', 'Sales less what the goods cost', $line['cells'][1]]);
                }
            }
            $rows[] = self::row(['Running costs', '', $profit[count($profit) - 2]['cells'][1]]);
            $rows[] = self::row([end($profit)['cells'][0] . ' after goods and running costs', '', end($profit)['cells'][1]], 'sum');
            $rows[] = self::row(['Money at the end of the period', '', ''], 'head');
            foreach ($this->sums(null, $filter['to']) as $sum) {
                if (in_array($sum['code'], Books::MONEY, true)) {
                    $rows[] = self::row([$sum['name'], '', $sum['amount']]);
                }
            }
        }
        return ['columns' => [['', false], ['', false], [$this->business['currency'], true]], 'rows' => $rows];
    }
}
