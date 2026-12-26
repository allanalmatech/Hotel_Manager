<?php
declare(strict_types=1);

namespace Hms;

/** Expenses, banking and the settings of the books. */
final class Finance
{
    public const ACTIONS = [
        'record-expense' => 'expenses.record', 'pay-expense' => 'expenses.record', 'decide-expense' => 'expenses.approve',
        'correct-expense' => 'expenses.approve', 'check-expense' => 'expenses.approve', 'attach-paper' => 'expenses.record',
        'record-move' => 'money.move', 'decide-move' => 'expenses.approve', 'correct-move' => 'expenses.approve',
        'save-category-account' => 'books.close', 'save-limit' => 'books.close', 'close-books' => 'books.close',
    ];
    /** Money can be moved between these. The owner account covers money put in, taken out, and what there was at the start. */
    public const PLACES = [Books::CASH, Books::MOBILE, Books::CARD, Books::BANK, Books::OWNER];
    private const LOOKBACK_DAYS = 180;

    private Db $db;
    private Books $books;
    private array $user;
    private array $business;
    /** @var array<int,array> departments in the user's scope */
    private array $departments;
    private int $property;
    private int $actor;
    private bool $wholeHotel;

    public function __construct(Db $db, array $user, array $business, array $departments)
    {
        $this->db = $db;
        $this->books = new Books($db);
        $this->user = $user;
        $this->business = $business;
        $this->departments = array_column($departments, null, 'id');
        $this->property = (int)$user['property_id'];
        $this->actor = (int)$user['id'];
        $this->wholeHotel = $user['department_id'] === null && $user['outlet_id'] === null;
    }

    private function may(string $permission): bool
    {
        return Platform::allows($this->user, $permission, $this->property);
    }

    public function wholeHotel(): bool
    {
        return $this->wholeHotel;
    }

    /** Approvers see every expense in their departments. Everyone else sees what they recorded. */
    private function visible(): array
    {
        $sql = 'x.property_id = ?';
        $args = [$this->property];
        if (!$this->may('expenses.approve') && !$this->may('ledgers.view')) {
            return [$sql . ' AND x.created_by = ?', [...$args, $this->actor]];
        }
        if (!$this->wholeHotel) {
            $ids = array_map('intval', array_keys($this->departments));
            $sql .= ' AND (x.created_by = ?' . ($ids ? ' OR x.department_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')' : '') . ')';
            $args = [...$args, $this->actor, ...$ids];
        }
        return [$sql, $args];
    }

    private const SELECT = 'SELECT x.*, a.name AS category, a.code, d.name AS department, u.name AS staff, r.name AS reviewer, p.name AS payer, c.name AS corrector,
        EXISTS (SELECT 1 FROM expense_files f WHERE f.expense_id = x.id) AS paper
        FROM expenses x JOIN accounts a ON a.id = x.account_id LEFT JOIN departments d ON d.id = x.department_id JOIN users u ON u.id = x.created_by
        LEFT JOIN users r ON r.id = x.decided_by LEFT JOIN users p ON p.id = x.paid_by LEFT JOIN users c ON c.id = x.corrected_by';

    /** @param array{from:string,to:string,category:int,status:string,sheet:int} $find */
    public function expenses(array $find): array
    {
        [$sql, $args] = $this->visible();
        if ($find['status'] === 'asked' || $find['status'] === 'approved') {
            // Work that is waiting is shown whatever its date.
            $sql .= ' AND x.status = ?';
            $args[] = $find['status'];
        } else {
            $sql .= ' AND x.expense_date BETWEEN ? AND ?';
            array_push($args, $find['from'], $find['to']);
        }
        if ($find['category']) {
            $sql .= ' AND x.account_id = ?';
            $args[] = $find['category'];
        }
        $offset = 100 * max(0, $find['sheet'] - 1);
        return $this->db->all(self::SELECT . " WHERE $sql ORDER BY x.expense_date DESC, x.id DESC LIMIT 100 OFFSET $offset", $args);
    }

    public function expense(int $id): array
    {
        [$sql, $args] = $this->visible();
        $expense = $this->db->one(self::SELECT . " WHERE $sql AND x.id = ?", [...$args, $id]);
        if (!$expense) {
            throw new Rejected('Expense not found.', 404);
        }
        return $expense + ['reasons' => $expense['checked_by'] === null && $this->may('expenses.approve') ? $this->reasons($expense) : []];
    }

    public function paper(int $id): array
    {
        $this->expense($id);
        $file = $this->db->one('SELECT mime, data FROM expense_files WHERE expense_id = ?', [$id]);
        if (!$file) {
            throw new Rejected('No paper was added to this expense.', 404);
        }
        return $file;
    }

    public function waiting(): int
    {
        [$sql, $args] = $this->visible();
        $moves = $this->wholeHotel ? (int)$this->db->one("SELECT COUNT(*) AS n FROM money_moves WHERE property_id = ? AND status = 'asked'", [$this->property])['n'] : 0;
        return $moves + (int)$this->db->one("SELECT COUNT(*) AS n FROM expenses x WHERE $sql AND x.status = 'asked'", $args)['n'];
    }

    /**
     * Expenses of the last 31 days that a person should look at, each with the reason in plain words.
     * These are questions, not accusations: nothing is blocked, and a reviewer can mark one as right.
     */
    public function worthChecking(): array
    {
        [$sql, $args] = $this->visible();
        $found = [];
        foreach ($this->db->all(self::SELECT . " WHERE $sql AND x.checked_by IS NULL AND x.status IN ('asked', 'approved', 'paid') AND x.expense_date >= ? ORDER BY x.id DESC LIMIT 200",
            [...$args, (new \DateTimeImmutable($this->books->today($this->property)))->modify('-31 days')->format('Y-m-d')]) as $expense) {
            $reasons = $this->reasons($expense);
            if ($reasons) {
                $found[] = $expense + ['reasons' => $reasons];
            }
        }
        return array_slice($found, 0, 10);
    }

    private function reasons(array $expense): array
    {
        $reasons = [];
        $money = fn(int $amount): string => Money::format($amount, $this->business['currency']);
        $day = static fn(string $date): string => (new \DateTimeImmutable($date))->format('j M');
        $twin = $this->db->one("SELECT number, expense_date, document <> '' AND document = ? AS same_paper FROM expenses WHERE property_id = ? AND id < ? AND status NOT IN ('refused', 'corrected')
            AND ((supplier <> '' AND supplier = ? AND document <> '' AND document = ?) OR (account_id = ? AND amount = ? AND ABS(DATEDIFF(expense_date, ?)) <= 14)) ORDER BY same_paper DESC, id DESC LIMIT 1",
            [$expense['document'], $this->property, (int)$expense['id'], $expense['supplier'], $expense['document'], (int)$expense['account_id'], (int)$expense['amount'], $expense['expense_date']]);
        if ($twin) {
            $reasons[] = $twin['same_paper'] ? 'Paper ' . $expense['document'] . ' was already used on expense ' . $twin['number'] . '.'
                : 'It may be entered twice. Expense ' . $twin['number'] . ' on ' . $day($twin['expense_date']) . ' has the same category and amount.';
        }
        $usual = $this->db->one("SELECT COUNT(*) AS n, COALESCE(AVG(amount), 0) AS average FROM expenses WHERE property_id = ? AND account_id = ? AND id <> ? AND status IN ('approved', 'paid')
            AND expense_date BETWEEN DATE_SUB(?, INTERVAL " . self::LOOKBACK_DAYS . ' DAY) AND ?', [$this->property, (int)$expense['account_id'], (int)$expense['id'], $expense['expense_date'], $expense['expense_date']]);
        $average = (int)round((float)$usual['average']);
        if ((int)$usual['n'] >= 3 && (int)$expense['amount'] * 2 > $average * 3) {
            $reasons[] = 'It is higher than usual. The average of ' . $usual['n'] . ' in this category over 6 months is ' . $money($average) . '.';
        }
        if (!$expense['paper'] && $expense['status'] === 'paid') {
            $reasons[] = 'It has no receipt or invoice.';
        }
        return $reasons;
    }

    /** Approved spending per category in the month of a date, next to its budget. */
    public function budgets(string $month): array
    {
        return $this->db->all("SELECT a.id, a.name, a.budget, a.active, COALESCE(SUM(x.amount), 0) AS spent FROM accounts a
            LEFT JOIN expenses x ON x.account_id = a.id AND x.status IN ('approved', 'paid') AND x.expense_date BETWEEN ? AND LAST_DAY(?)
            WHERE a.property_id = ? AND a.category = 1 GROUP BY a.id, a.name, a.budget, a.active, a.code ORDER BY a.code", [substr($month, 0, 7) . '-01', $month, $this->property]);
    }

    public function categories(): array
    {
        return $this->db->all('SELECT id, name FROM accounts WHERE property_id = ? AND category = 1 AND active = 1 ORDER BY code', [$this->property]);
    }

    public function moves(): array
    {
        $own = $this->may('expenses.approve') && $this->wholeHotel ? '' : ' AND m.created_by = ' . $this->actor;
        return $this->db->all("SELECT m.*, f.name AS source, t.name AS target, u.name AS staff, r.name AS reviewer FROM money_moves m JOIN accounts f ON f.id = m.from_account
            JOIN accounts t ON t.id = m.to_account JOIN users u ON u.id = m.created_by LEFT JOIN users r ON r.id = m.decided_by
            WHERE m.property_id = ?$own ORDER BY m.status = 'asked' DESC, m.id DESC LIMIT 100", [$this->property]);
    }

    /** Performs one action and returns the address to show next. */
    public function action(string $action): string
    {
        if (!isset(self::ACTIONS[$action]) || !$this->may(self::ACTIONS[$action])) {
            throw new Rejected('You do not have permission for this action.', 403);
        }
        // Read outside the transaction: re-encoding a photo is slow.
        $paper = in_array($action, ['record-expense', 'attach-paper'], true) ? self::uploadedPaper() : null;
        try {
            return $this->db->retry(function () use ($action, $paper): string {
                if (!$this->db->one('SELECT id FROM users WHERE id = ? AND active = 1 AND session_version = ? FOR SHARE', [$this->actor, (int)$this->user['session_version']])) {
                    throw new Rejected('Your session is no longer active.', 403);
                }
                return match ($action) {
                    'record-expense' => $this->recordExpense($paper),
                    'attach-paper' => $this->attach($paper),
                    'decide-expense' => $this->decideExpense(),
                    'pay-expense' => $this->payExpense(),
                    'correct-expense' => $this->correctExpense(),
                    'check-expense' => $this->checkExpense(),
                    'record-move' => $this->recordMove(),
                    'decide-move' => $this->decideMove(),
                    'correct-move' => $this->correctMove(),
                    'save-category-account' => $this->saveCategory(),
                    'save-limit' => $this->saveLimit(),
                    'close-books' => $this->closeBooks(),
                };
            });
        } catch (\mysqli_sql_exception $error) {
            if ($error->getCode() === 1062) {
                throw new Rejected('That name is already in use.', 409);
            }
            throw $error;
        }
    }

    private function log(string $event, int $subject): void
    {
        $this->db->run('INSERT INTO audit_events (property_id, actor_id, action, subject_id) VALUES (?, ?, ?, ?)', [$this->property, $this->actor, $event, $subject]);
    }

    private function date(string $key): string
    {
        $value = input($key, 10);
        if (!preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D', $value) || !checkdate((int)substr($value, 5, 2), (int)substr($value, 8, 2), (int)substr($value, 0, 4)) || $value > $this->books->today($this->property)) {
            throw new Rejected('Choose a date that is not in the future.');
        }
        return $value;
    }

    private function notClosed(string $date): void
    {
        $closed = $this->db->one('SELECT books_closed_to FROM properties WHERE id = ? FOR SHARE', [$this->property])['books_closed_to'];
        if ($closed !== null && $date <= $closed) {
            throw new Rejected('The books are closed up to ' . $closed . '. Use a later date.', 409);
        }
    }

    /** Nobody decides on their own request, except the protected owner role, who may be the only reviewer. */
    private function notOwn(array $record): bool
    {
        $own = (int)$record['created_by'] === $this->actor;
        if ($own && empty($this->user['protected_role'])) {
            throw new Rejected('Someone else must decide on what you recorded.', 403);
        }
        return $own;
    }

    private function lockExpense(string $status): array
    {
        [$sql, $args] = $this->visible();
        $expense = $this->db->one("SELECT x.* FROM expenses x WHERE $sql AND x.id = ? FOR UPDATE", [...$args, positiveId('expense_id')]);
        if (!$expense) {
            throw new Rejected('Expense not found.', 404);
        }
        if ($expense['status'] !== $status) {
            throw new Rejected('This expense has changed. Reload the page.', 409);
        }
        return $expense;
    }

    /** @return array{string,string}|null type and content */
    private static function uploadedPaper(): ?array
    {
        $file = $_FILES['paper'] ?? null;
        if (is_array($file) && ($file['error'] ?? null) === UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name']) && file_get_contents($file['tmp_name'], false, null, 0, 5) === '%PDF-') {
            if ($file['size'] > 5000000) {
                throw new Rejected('The PDF is too large. Use one up to 5 MB.');
            }
            return ['application/pdf', (string)file_get_contents($file['tmp_name'])];
        }
        $jpeg = Catalog::uploadedImage('paper', 1600);
        return $jpeg === null ? null : ['image/jpeg', $jpeg];
    }

    private function recordExpense(?array $paper): string
    {
        $key = requestKey();
        $earlier = $this->db->one('SELECT id, created_by FROM expenses WHERE property_id = ? AND request_key = ?', [$this->property, $key]);
        if ($earlier) {
            if ((int)$earlier['created_by'] !== $this->actor) {
                throw new Rejected('Reload the page and try again.', 409);
            }
            return 'expense&id=' . $earlier['id'];
        }
        $account = positiveId('category');
        if (!$this->db->one('SELECT id FROM accounts WHERE id = ? AND property_id = ? AND category = 1 AND active = 1', [$account, $this->property])) {
            throw new Rejected('Choose what kind of expense it is.');
        }
        $department = input('department', 10, false) === '' ? null : positiveId('department');
        if ($department === null ? !$this->wholeHotel : !isset($this->departments[$department])) {
            throw new Rejected('Choose a department you work in.', 403);
        }
        $amount = Money::input('amount', $this->business['currency']);
        if ($amount < 1) {
            throw new Rejected('Enter an amount above zero.');
        }
        $date = $this->date('expense_date');
        $this->notClosed($date);
        $detail = input('detail', 120);
        $fields = [input('supplier', 80, false), input('document', 40, false)];
        $method = input('method', 20, false);
        $number = $this->db->next($this->property, 'expense');
        $this->db->run('INSERT INTO expenses (property_id, number, request_key, account_id, department_id, detail, supplier, document, amount, expense_date, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->property, $number, $key, $account, $department, $detail, ...$fields, $amount, $date, $this->actor]);
        $id = $this->db->id();
        if ($paper) {
            $this->db->run('INSERT INTO expense_files (expense_id, mime, data) VALUES (?, ?, ?)', [$id, ...$paper]);
        }
        $this->log('expense.record', $id);
        // Small amounts, and anything the owner records, need no second person.
        $limit = (int)$this->db->one('SELECT expense_limit FROM properties WHERE id = ?', [$this->property])['expense_limit'];
        if ($amount <= $limit || !empty($this->user['protected_role'])) {
            $expense = $this->db->one('SELECT * FROM expenses WHERE id = ? FOR UPDATE', [$id]);
            $this->approve($expense, $amount <= $limit ? 'Within the spending limit' : '', $amount <= $limit ? '.limit' : '.own');
            if ($method !== '') {
                $this->pay($expense, $method, $date);
            }
        }
        return 'expense&id=' . $id;
    }

    private function attach(?array $paper): string
    {
        [$sql, $args] = $this->visible();
        $id = positiveId('expense_id');
        if (!$this->db->one("SELECT x.id FROM expenses x WHERE $sql AND x.id = ? FOR UPDATE", [...$args, $id])) {
            throw new Rejected('Expense not found.', 404);
        }
        if (!$paper) {
            throw new Rejected('Choose a photo or PDF first.');
        }
        if ($this->db->one('SELECT expense_id FROM expense_files WHERE expense_id = ?', [$id])) {
            throw new Rejected('This expense already has its paper. It cannot be replaced.', 409);
        }
        $this->db->run('INSERT INTO expense_files (expense_id, mime, data) VALUES (?, ?, ?)', [$id, ...$paper]);
        $this->log('expense.paper', $id);
        return 'expense&id=' . $id;
    }

    private function decideExpense(): string
    {
        $expense = $this->lockExpense('asked');
        $own = $this->notOwn($expense);
        $decision = input('decision', 10);
        if (!in_array($decision, ['approved', 'refused'], true)) {
            throw new Rejected('Choose to agree or refuse.');
        }
        $note = input('decision_note', 200, $decision === 'refused');
        if ($decision === 'approved') {
            $this->approve($expense, $note, $own ? '.own' : '');
        } else {
            $this->db->run("UPDATE expenses SET status = 'refused', decided_by = ?, decided_at = UTC_TIMESTAMP(6), decision_note = ? WHERE id = ?", [$this->actor, $note, (int)$expense['id']]);
            $this->log('expense.refused', (int)$expense['id']);
        }
        return 'expense&id=' . $expense['id'];
    }

    private function approve(array $expense, string $note, string $suffix): void
    {
        $id = (int)$expense['id'];
        $this->db->run("UPDATE expenses SET status = 'approved', decided_by = ?, decided_at = UTC_TIMESTAMP(6), decision_note = ? WHERE id = ?", [$this->actor, $note, $id]);
        $department = $expense['department_id'] === null ? null : (int)$expense['department_id'];
        $this->books->post($this->property, $this->actor, $expense['expense_date'], 'expense', $id, 'Expense ' . $expense['number'], $expense['detail'],
            [[(int)$expense['account_id'], (int)$expense['amount'], $department], [Books::SUPPLIERS, -(int)$expense['amount'], $department]]);
        $this->log('expense.approved' . $suffix, $id);
    }

    private function payExpense(): string
    {
        $expense = $this->lockExpense('approved');
        $this->pay($expense, input('method', 20), null);
        return 'expense&id=' . $expense['id'];
    }

    /** "till" takes the cash out of the person's own open till, so their closing count expects it to be gone. */
    private function pay(array $expense, string $method, ?string $date): void
    {
        $shift = null;
        if ($method === 'till') {
            $shift = $this->db->one('SELECT id FROM till_shifts WHERE open_user_id = ? FOR UPDATE', [$this->actor])['id'] ?? null;
            if ($shift === null) {
                throw new Rejected('Open your till before paying from it.', 409);
            }
            $method = 'cash';
            $date = null;
        } elseif (!isset(Books::MONEY[$method])) {
            throw new Rejected('Choose how it was paid.');
        }
        $id = (int)$expense['id'];
        $this->db->run("UPDATE expenses SET status = 'paid', method = ?, shift_id = ?, reference = ?, paid_by = ?, paid_at = UTC_TIMESTAMP(6) WHERE id = ?",
            [$method, $shift, input('reference', 60, false), $this->actor, $id]);
        $department = $expense['department_id'] === null ? null : (int)$expense['department_id'];
        $this->books->post($this->property, $this->actor, $date, 'expense-paid', $id, 'Expense ' . $expense['number'], $expense['detail'] . ($expense['supplier'] === '' ? '' : ', ' . $expense['supplier']),
            [[Books::SUPPLIERS, (int)$expense['amount'], $department], [Books::MONEY[$method], -(int)$expense['amount'], $department]]);
        $this->log('expense.paid', $id);
    }

    /** The first entry stays. A second one undoes it, dated today, and the expense is marked as corrected. */
    private function correctExpense(): string
    {
        [$sql, $args] = $this->visible();
        $id = positiveId('expense_id');
        $expense = $this->db->one("SELECT x.*, s.closed_at FROM expenses x LEFT JOIN till_shifts s ON s.id = x.shift_id WHERE $sql AND x.id = ? FOR UPDATE", [...$args, $id]);
        if (!$expense) {
            throw new Rejected('Expense not found.', 404);
        }
        if (!in_array($expense['status'], ['approved', 'paid'], true)) {
            throw new Rejected('This expense has changed. Reload the page.', 409);
        }
        $this->notOwn($expense);
        $note = input('correction_note', 200);
        $amount = (int)$expense['amount'];
        $department = $expense['department_id'] === null ? null : (int)$expense['department_id'];
        // If the till was already counted without this money, the mistake showed up there as a difference, so it is undone there.
        $back = $expense['status'] === 'approved' ? Books::SUPPLIERS : ($expense['closed_at'] !== null ? Books::TILL_GAP : Books::MONEY[$expense['method']]);
        $this->books->post($this->property, $this->actor, null, 'expense-corrected', $id, 'Expense ' . $expense['number'], 'Corrected: ' . $note,
            [[$back, $amount, $department], [(int)$expense['account_id'], -$amount, $department]]);
        $this->db->run("UPDATE expenses SET status = 'corrected', corrected_by = ?, corrected_at = UTC_TIMESTAMP(6), correction_note = ? WHERE id = ?", [$this->actor, $note, $id]);
        $this->log('expense.corrected', $id);
        return 'expense&id=' . $id;
    }

    private function checkExpense(): string
    {
        [$sql, $args] = $this->visible();
        $id = positiveId('expense_id');
        $expense = $this->db->one("SELECT x.* FROM expenses x WHERE $sql AND x.id = ? FOR UPDATE", [...$args, $id]);
        if (!$expense) {
            throw new Rejected('Expense not found.', 404);
        }
        $this->notOwn($expense);
        $this->db->run('UPDATE expenses SET checked_by = ?, check_note = ? WHERE id = ?', [$this->actor, input('check_note', 200, false), $id]);
        $this->log('expense.checked', $id);
        return input('back', 10, false) === 'list' ? 'expenses' : 'expense&id=' . $id;
    }

    private function recordMove(): string
    {
        $key = requestKey();
        if ($this->db->one('SELECT id FROM money_moves WHERE property_id = ? AND request_key = ?', [$this->property, $key])) {
            return 'banking';
        }
        $places = [];
        foreach (['from', 'to'] as $end) {
            $code = input($end, 10);
            if (!in_array($code, self::PLACES, true)) {
                throw new Rejected('Choose where the money moved from and to.');
            }
            $places[] = (int)$this->db->one('SELECT id FROM accounts WHERE property_id = ? AND code = ?', [$this->property, $code])['id'];
        }
        if ($places[0] === $places[1]) {
            throw new Rejected('Choose two different places.');
        }
        $amount = Money::input('amount', $this->business['currency']);
        if ($amount < 1) {
            throw new Rejected('Enter an amount above zero.');
        }
        $date = $this->date('move_date');
        $this->notClosed($date);
        $number = $this->db->next($this->property, 'move');
        $this->db->run('INSERT INTO money_moves (property_id, number, request_key, from_account, to_account, amount, move_date, reference, note, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->property, $number, $key, ...$places, $amount, $date, input('reference', 60, false), input('note', 200, false), $this->actor]);
        $id = $this->db->id();
        $this->log('move.record', $id);
        if (!empty($this->user['protected_role'])) {
            $this->confirmMove($this->db->one('SELECT * FROM money_moves WHERE id = ? FOR UPDATE', [$id]), '', '.own');
        }
        return 'banking';
    }

    private function lockMove(string $status): array
    {
        if (!$this->wholeHotel) {
            throw new Rejected('Only someone responsible for the whole hotel can decide on banking.', 403);
        }
        $move = $this->db->one('SELECT * FROM money_moves WHERE id = ? AND property_id = ? FOR UPDATE', [positiveId('move_id'), $this->property]);
        if (!$move) {
            throw new Rejected('Record not found.', 404);
        }
        if ($move['status'] !== $status) {
            throw new Rejected('This has already been decided. Reload the page.', 409);
        }
        return $move;
    }

    private function decideMove(): string
    {
        $move = $this->lockMove('asked');
        $own = $this->notOwn($move);
        $decision = input('decision', 10);
        if (!in_array($decision, ['approved', 'refused'], true)) {
            throw new Rejected('Choose to agree or refuse.');
        }
        $note = input('decision_note', 200, $decision === 'refused');
        if ($decision === 'approved') {
            $this->confirmMove($move, $note, $own ? '.own' : '');
        } else {
            $this->db->run("UPDATE money_moves SET status = 'refused', decided_by = ?, decided_at = UTC_TIMESTAMP(6), decision_note = ? WHERE id = ?", [$this->actor, $note, (int)$move['id']]);
            $this->log('move.refused', (int)$move['id']);
        }
        return 'banking';
    }

    private function confirmMove(array $move, string $note, string $suffix): void
    {
        $id = (int)$move['id'];
        $this->db->run("UPDATE money_moves SET status = 'done', decided_by = ?, decided_at = UTC_TIMESTAMP(6), decision_note = ? WHERE id = ?", [$this->actor, $note, $id]);
        $names = array_column($this->db->all('SELECT id, name FROM accounts WHERE id IN (?, ?)', [(int)$move['from_account'], (int)$move['to_account']]), 'name', 'id');
        $detail = 'Moved from ' . $names[$move['from_account']] . ' to ' . $names[$move['to_account']] . ($move['reference'] === '' ? '' : ', ' . $move['reference']);
        $this->books->post($this->property, $this->actor, $move['move_date'], 'move', $id, 'Move ' . $move['number'], $detail,
            [[(int)$move['to_account'], (int)$move['amount'], null], [(int)$move['from_account'], -(int)$move['amount'], null]]);
        $this->log('move.approved' . $suffix, $id);
    }

    private function correctMove(): string
    {
        $move = $this->lockMove('done');
        $this->notOwn($move);
        $note = input('correction_note', 200);
        $id = (int)$move['id'];
        $this->books->post($this->property, $this->actor, null, 'move-corrected', $id, 'Move ' . $move['number'], 'Corrected: ' . $note,
            [[(int)$move['from_account'], (int)$move['amount'], null], [(int)$move['to_account'], -(int)$move['amount'], null]]);
        $this->db->run("UPDATE money_moves SET status = 'corrected', decided_by = ?, decided_at = UTC_TIMESTAMP(6), decision_note = ? WHERE id = ?", [$this->actor, $note, $id]);
        $this->log('move.corrected', $id);
        return 'banking';
    }

    private function saveCategory(): string
    {
        $name = input('category_name', 80);
        $budget = input('budget', 24, false) === '' ? null : Money::input('budget', $this->business['currency']);
        if (input('category_id', 10, false) === '') {
            // Codes after 7000 belong to categories the hotel adds.
            $code = (string)(7000 + $this->db->next($this->property, 'account'));
            $this->db->run("INSERT INTO accounts (property_id, code, name, kind, category, budget) VALUES (?, ?, ?, 'expense', 1, ?)", [$this->property, $code, $name, $budget]);
            $id = $this->db->id();
        } else {
            $id = positiveId('category_id');
            $account = $this->db->one('SELECT code FROM accounts WHERE id = ? AND property_id = ? AND category = 1 FOR UPDATE', [$id, $this->property]);
            if (!$account) {
                throw new Rejected('Category not found.', 404);
            }
            $this->db->run('UPDATE accounts SET name = ?, budget = ?, active = ? WHERE id = ?', [$name, $budget, (int)(isset($_POST['active']) || $account['code'] === Books::STOCK_BOUGHT), $id]);
        }
        $this->log('expense.category', $id);
        return 'budgets';
    }

    private function saveLimit(): string
    {
        $this->db->run('UPDATE properties SET expense_limit = ? WHERE id = ?', [Money::input('expense_limit', $this->business['currency']), $this->property]);
        $this->log('expense.limit', $this->property);
        return 'budgets';
    }

    /** Closing stops new entries on or before a date. Opening again is possible, and is logged. */
    private function closeBooks(): string
    {
        $date = input('closed_to', 10, false) === '' ? null : $this->date('closed_to');
        if ($date !== null && $date >= $this->books->today($this->property)) {
            throw new Rejected('Only finished days can be closed. Choose yesterday or earlier.');
        }
        $before = $this->db->one('SELECT books_closed_to FROM properties WHERE id = ? FOR UPDATE', [$this->property])['books_closed_to'];
        if ($date !== null) {
            $open = (int)$this->db->one("SELECT (SELECT COUNT(*) FROM expenses WHERE property_id = ? AND status = 'asked' AND expense_date <= ?)
                + (SELECT COUNT(*) FROM money_moves WHERE property_id = ? AND status = 'asked' AND move_date <= ?) AS n", [$this->property, $date, $this->property, $date])['n'];
            if ($open) {
                throw new Rejected('Some expenses or money moves up to that date still wait for a decision (' . $open . '). Decide on them first.', 409);
            }
        }
        $this->db->run('UPDATE properties SET books_closed_to = ? WHERE id = ?', [$date, $this->property]);
        $this->log($date === null || ($before !== null && $date < $before) ? 'books.reopen' : 'books.close', $this->property);
        return 'budgets';
    }
}
