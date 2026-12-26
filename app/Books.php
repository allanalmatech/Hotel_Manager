<?php
declare(strict_types=1);

namespace Hms;

/**
 * Double-entry books. Every sale, payment, refund, stock change, expense and money move posts here inside its own
 * transaction, so the books cannot disagree with the records. Nothing is ever typed in, changed or deleted.
 */
final class Books
{
    public const CASH = '1000';
    public const MOBILE = '1010';
    public const CARD = '1020';
    public const BANK = '1030';
    public const GUESTS = '1100';
    public const STOCK = '1200';
    public const SUPPLIERS = '2000';
    /** Goods received add to this and paying for them takes it back, so buying stock is not counted as a cost twice. */
    public const STOCK_BOUGHT = '2100';
    /** Money from guests who have not arrived yet. It moves to their bill when they check in. */
    public const DEPOSITS = '2200';
    public const OWNER = '3000';
    public const SALES = '4000';
    public const GOODS_SOLD = '5000';
    public const STOCK_LOST = '5100';
    public const TILL_GAP = '5200';
    public const MONEY = ['cash' => self::CASH, 'mobile_money' => self::MOBILE, 'card' => self::CARD, 'bank_transfer' => self::BANK];
    /** Code => name, kind, whether staff can choose it as a spending category. Kept equal to migrations 005 and 008. */
    private const STARTERS = [
        self::CASH => ['Cash', 'asset', 0], self::MOBILE => ['Mobile money', 'asset', 0], self::CARD => ['Card payments', 'asset', 0], self::BANK => ['Bank', 'asset', 0],
        self::GUESTS => ['Owed by guests', 'asset', 0], self::STOCK => ['Stock on the shelf', 'asset', 0],
        self::SUPPLIERS => ['Owed to suppliers', 'liability', 0], self::STOCK_BOUGHT => ['Stock bought for selling', 'liability', 1], self::DEPOSITS => ['Deposits from guests', 'liability', 0],
        self::OWNER => ['Owner and opening balances', 'equity', 0], self::SALES => ['Sales', 'income', 0],
        self::GOODS_SOLD => ['Cost of goods sold', 'expense', 0], self::STOCK_LOST => ['Stock lost, wasted or revalued', 'expense', 0], self::TILL_GAP => ['Till differences', 'expense', 0],
        '6010' => ['Power, water and internet', 'expense', 1], '6020' => ['Cleaning supplies', 'expense', 1], '6030' => ['Wages and staff allowances', 'expense', 1],
        '6040' => ['Repairs and maintenance', 'expense', 1], '6050' => ['Food and kitchen supplies', 'expense', 1], '6060' => ['Transport and fuel', 'expense', 1],
        '6070' => ['Rent', 'expense', 1], '6080' => ['Licences and taxes', 'expense', 1], '6090' => ['Bank and mobile money charges', 'expense', 1],
        '6100' => ['Advertising', 'expense', 1], '6900' => ['Other expenses', 'expense', 1],
    ];

    private Db $db;

    public function __construct(Db $db)
    {
        $this->db = $db;
    }

    public function seed(int $property): void
    {
        foreach (self::STARTERS as $code => [$name, $kind, $category]) {
            $this->db->run('INSERT INTO accounts (property_id, code, name, kind, category) VALUES (?, ?, ?, ?, ?)', [$property, (string)$code, $name, $kind, $category]);
        }
    }

    public function today(int $property): string
    {
        $zone = $this->db->one('SELECT timezone FROM properties WHERE id = ?', [$property])['timezone'];
        return (new \DateTimeImmutable('now', new \DateTimeZone($zone)))->format('Y-m-d');
    }

    public function department(int $outlet): int
    {
        return (int)$this->db->one('SELECT department_id FROM outlets WHERE id = ?', [$outlet])['department_id'];
    }

    /**
     * Runs inside the caller's transaction. Lines are [account code or ID, amount, department ID or null]: positive is a debit.
     * A null date means today in the hotel's timezone.
     */
    public function post(int $property, int $actor, ?string $date, string $source, int $sourceId, string $document, string $detail, array $lines): void
    {
        $lines = array_values(array_filter($lines, static fn(array $line): bool => $line[1] !== 0));
        if (array_sum(array_column($lines, 1)) !== 0) {
            throw new \LogicException('Unbalanced entry for ' . $source);
        }
        if (!$lines) {
            return;
        }
        if ($date === null) {
            // Today can never be closed, so a sale does not have to wait for a lock here.
            $date = $this->today($property);
        } else {
            // The lock keeps the books from being closed over an entry that is still being written.
            $closed = $this->db->one('SELECT books_closed_to FROM properties WHERE id = ? FOR SHARE', [$property])['books_closed_to'];
            if ($closed !== null && $date <= $closed) {
                throw new Rejected('The books are closed up to ' . $closed . '. Use a later date.', 409);
            }
        }
        $this->db->run('INSERT INTO journal_entries (property_id, entry_date, source, source_id, document, detail, actor_id) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$property, $date, $source, $sourceId, $document, mb_substr($detail, 0, 200), $actor]);
        $entry = $this->db->id();
        foreach ($lines as $index => [$account, $amount, $department]) {
            $id = is_int($account) ? $account : (int)($this->db->one('SELECT id FROM accounts WHERE property_id = ? AND code = ?', [$property, $account])['id'] ?? 0);
            $this->db->run('INSERT INTO journal_lines (entry_id, line_no, account_id, department_id, amount) VALUES (?, ?, ?, ?, ?)', [$entry, $index + 1, $id, $department, $amount]);
        }
    }

    /** Posts the exact opposite of earlier entries as one new entry. */
    public function reverse(int $property, int $actor, array $entryIds, string $source, int $sourceId, string $document, string $detail): void
    {
        if (!$entryIds) {
            return;
        }
        $marks = implode(',', array_fill(0, count($entryIds), '?'));
        $lines = [];
        foreach ($this->db->all("SELECT account_id, department_id, SUM(amount) AS amount FROM journal_lines WHERE entry_id IN ($marks) GROUP BY account_id, department_id", $entryIds) as $line) {
            $lines[] = [(int)$line['account_id'], -(int)$line['amount'], $line['department_id'] === null ? null : (int)$line['department_id']];
        }
        $this->post($property, $actor, null, $source, $sourceId, $document, $detail, $lines);
    }

    public function accounts(int $property): array
    {
        return $this->db->all('SELECT * FROM accounts WHERE property_id = ? ORDER BY code', [$property]);
    }

    /** Balance of the four money accounts today: cash, mobile money, card and bank. */
    public function money(int $property): array
    {
        return array_map('intval', array_column($this->db->all("SELECT a.name, COALESCE(SUM(l.amount), 0) AS balance FROM accounts a LEFT JOIN journal_lines l ON l.account_id = a.id
            WHERE a.property_id = ? AND a.code IN ('1000', '1010', '1020', '1030') GROUP BY a.id, a.name ORDER BY a.code", [$property]), 'balance', 'name'));
    }
}
