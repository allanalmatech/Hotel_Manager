<?php
declare(strict_types=1);

namespace Hms;

/**
 * Services booked by time: who comes when, how many places are left, and what is kept for the guest meanwhile.
 *
 * Lock order inside every transaction: actor, visit, room booking, service, document sequence.
 */
final class Visits
{
    public const ACTIONS = ['add-visit' => 'sessions.manage', 'start-visit' => 'sessions.manage', 'move-visit' => 'sessions.manage', 'finish-visit' => 'sessions.manage',
        'cancel-visit' => 'sessions.manage', 'save-service' => 'catalog.manage'];
    private const MOST_TIMES = 12;
    private const LIST = "SELECT v.*, i.name AS service, r.number AS room, o.number AS order_number, o.booking_id AS on_bill, o.status AS order_status,
        CAST(o.total AS SIGNED) - CAST(o.cancelled_total AS SIGNED) - CAST(o.paid AS SIGNED) + CAST(o.refunded AS SIGNED) AS due
        FROM visits v JOIN service_times s ON s.id = v.service_id JOIN catalog_items i ON i.id = s.item_id
        LEFT JOIN bookings b ON b.id = v.booking_id LEFT JOIN rooms r ON r.id = b.room_id LEFT JOIN orders o ON o.id = v.order_id";

    private Db $db;
    private array $user;
    private array $business;
    private array $outlets;
    private int $property;
    private int $actor;
    private \DateTimeImmutable $now;

    /** @param array<int,array> $outlets outlets inside the user's work scope */
    public function __construct(Db $db, array $user, array $business, array $outlets)
    {
        $this->db = $db;
        $this->user = $user;
        $this->business = $business;
        $this->outlets = array_column($outlets, null, 'id');
        $this->property = (int)$user['property_id'];
        $this->actor = (int)$user['id'];
        $this->now = new \DateTimeImmutable('now', new \DateTimeZone($business['timezone']));
    }

    private function may(string $permission): bool
    {
        return Platform::allows($this->user, $permission, $this->property);
    }

    private function inScope(): array
    {
        $ids = array_map('intval', array_keys($this->outlets));
        return $ids ? ['s.outlet_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids] : ['1 = 0', []];
    }

    // ---- Reading

    public function services(bool $all = false): array
    {
        [$scope, $args] = $this->inScope();
        return $this->db->all("SELECT s.*, i.name, i.price, i.unit, o.name AS outlet FROM service_times s JOIN catalog_items i ON i.id = s.item_id JOIN outlets o ON o.id = s.outlet_id
            WHERE s.property_id = ? AND $scope" . ($all ? '' : ' AND s.active = 1') . ' ORDER BY i.name', [$this->property, ...$args]);
    }

    /** Services in the catalog that are not booked by time yet. */
    public function candidates(): array
    {
        return $this->db->all("SELECT i.id, i.name FROM catalog_items i WHERE i.property_id = ? AND i.kind = 'service' AND i.active = 1 AND i.approval = 'approved'
            AND NOT EXISTS (SELECT 1 FROM service_times s WHERE s.item_id = i.id) AND NOT EXISTS (SELECT 1 FROM room_types t WHERE t.item_id = i.id) ORDER BY i.name", [$this->property]);
    }

    public static function clock(int $minutes): string
    {
        return sprintf('%02d:%02d', intdiv($minutes, 60) % 24, $minutes % 60);
    }

    private static function moment(string $day, int $minutes): string
    {
        return (new \DateTimeImmutable($day))->modify("+$minutes minutes")->format('Y-m-d H:i:s');
    }

    /** Every time of one day, with its guests and the places left. */
    public function day(array $service, string $day): array
    {
        $visits = $this->db->all(self::LIST . " WHERE v.service_id = ? AND v.status <> 'cancelled' AND v.starts < ? AND v.ends > ? ORDER BY v.starts, v.id", [(int)$service['id'], self::moment($day, 1440), self::moment($day, 0)]);
        $now = $this->now->format('Y-m-d H:i:s');
        $slots = [];
        for ($at = (int)$service['opens']; $at + (int)$service['minutes'] <= (int)$service['closes']; $at += (int)$service['minutes']) {
            [$from, $to] = [self::moment($day, $at), self::moment($day, $at + (int)$service['minutes'])];
            $here = array_values(array_filter($visits, static fn(array $visit): bool => $visit['starts'] < $to && $visit['ends'] > $from));
            $slots[] = ['time' => self::clock($at), 'visits' => $here, 'left' => max(0, (int)$service['places'] - self::taken($here)), 'over' => $to <= $now, 'now' => $from <= $now && $to > $now];
        }
        return $slots;
    }

    private static function taken(array $visits): int
    {
        return array_sum(array_column($visits, 'places'));
    }

    /** Guests who are inside, at any service, longest first. */
    public function inside(): array
    {
        [$scope, $args] = $this->inScope();
        return $this->db->all(self::LIST . " WHERE v.property_id = ? AND $scope AND v.status = 'in' ORDER BY v.ends, v.id", [$this->property, ...$args]);
    }

    /** Finds a visit by its slip, its receipt, a locker, a name or a phone number. */
    public function find(string $words): array
    {
        [$scope, $args] = $this->inScope();
        if (preg_match('/^([RS])0*([1-9][0-9]{0,8})$/Di', $words, $code)) {
            $match = strtoupper($code[1]) === 'S' ? 'v.number = ?' : 'v.order_id = (SELECT order_id FROM receipts WHERE property_id = v.property_id AND number = ?)';
            return $this->db->all(self::LIST . " WHERE v.property_id = ? AND $scope AND $match", [$this->property, ...$args, (int)$code[2]]);
        }
        $like = '%' . addcslashes($words, '%_\\') . '%';
        return $this->db->all(self::LIST . " WHERE v.property_id = ? AND $scope AND (v.guest LIKE ? OR v.phone LIKE ? OR (v.tag = ? AND v.status = 'in')) ORDER BY v.starts DESC LIMIT 50", [$this->property, ...$args, $like, $like, $words]);
    }

    public function visit(int $id): array
    {
        [$scope, $args] = $this->inScope();
        $visit = $this->db->one(str_replace('SELECT v.*,', 'SELECT v.*, s.outlet_id, s.minutes, i.price, c.name AS created_name, a.name AS started_name, f.name AS finished_name,', self::LIST)
            . " JOIN users c ON c.id = v.created_by LEFT JOIN users a ON a.id = v.started_by LEFT JOIN users f ON f.id = v.finished_by WHERE v.property_id = ? AND $scope AND v.id = ?", [$this->property, ...$args, $id]);
        return $visit ?? throw new Rejected('Visit not found.', 404);
    }

    // ---- Changing

    /** Performs one action and returns the address to show next. */
    public function action(string $action): string
    {
        if (!isset(self::ACTIONS[$action]) || !$this->may(self::ACTIONS[$action])) {
            throw new Rejected('You do not have permission for this action.', 403);
        }
        return $this->db->retry(function () use ($action): string {
            if (!$this->db->one('SELECT id FROM users WHERE id = ? AND active = 1 AND session_version = ? FOR SHARE', [$this->actor, (int)$this->user['session_version']])) {
                throw new Rejected('Your session is no longer active.', 403);
            }
            return match ($action) {
                'add-visit' => $this->add(),
                'start-visit' => $this->start(),
                'move-visit' => $this->move(),
                'finish-visit' => $this->finish(),
                'cancel-visit' => $this->cancel(),
                'save-service' => $this->saveService(),
            };
        });
    }

    private function log(string $event, int $subject): void
    {
        $this->db->run('INSERT INTO audit_events (property_id, actor_id, action, subject_id) VALUES (?, ?, ?, ?)', [$this->property, $this->actor, $event, $subject]);
    }

    private static function whole(string $key, int $least, int $most, string $message): int
    {
        $value = input($key, 4);
        if (!ctype_digit($value) || (int)$value < $least || (int)$value > $most) {
            throw new Rejected($message);
        }
        return (int)$value;
    }

    private static function minutes(string $key): int
    {
        if (!preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/D', input($key, 5), $time)) {
            throw new Rejected('Check the time.');
        }
        return (int)$time[1] * 60 + (int)$time[2];
    }

    /** The lock makes two people who add guests to the same service wait for each other. */
    private function lockService(int $id): array
    {
        [$scope, $args] = $this->inScope();
        return $this->db->one("SELECT s.* FROM service_times s WHERE s.id = ? AND s.property_id = ? AND s.active = 1 AND $scope FOR UPDATE", [$id, $this->property, ...$args])
            ?? throw new Rejected('That service is not booked by time here.', 404);
    }

    private function lockVisit(string ...$statuses): array
    {
        [$scope, $args] = $this->inScope();
        $visit = $this->db->one("SELECT v.* FROM visits v JOIN service_times s ON s.id = v.service_id WHERE v.id = ? AND v.property_id = ? AND $scope FOR UPDATE OF v", [positiveId('visit_id'), $this->property, ...$args]);
        if (!$visit) {
            throw new Rejected('Visit not found.', 404);
        }
        if (!in_array($visit['status'], $statuses, true)) {
            throw new Rejected('This visit has changed. Reload the page.', 409);
        }
        return $visit;
    }

    /** Reads the chosen time and checks that enough places are free for all of it. @return array{string,string} */
    private function slot(array $service, int $times, int $places, int $except = 0): array
    {
        $day = input('day', 10);
        $at = self::minutes('time');
        $length = (int)$service['minutes'];
        if (!preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D', $day) || !checkdate((int)substr($day, 5, 2), (int)substr($day, 8, 2), (int)substr($day, 0, 4)) || $day > $this->now->modify('+1 year')->format('Y-m-d')) {
            throw new Rejected('Choose a day within one year.');
        }
        if ($at < (int)$service['opens'] || ($at - (int)$service['opens']) % $length !== 0 || $at + $length * $times > (int)$service['closes']) {
            throw new Rejected('Choose a time from the list, and end before closing.');
        }
        if (self::moment($day, $at + $length) <= $this->now->format('Y-m-d H:i:s')) {
            throw new Rejected('That time is over. Choose a later one.');
        }
        for ($i = 0; $i < $times; $i++) {
            [$from, $to] = [self::moment($day, $at + $length * $i), self::moment($day, $at + $length * ($i + 1))];
            // A locking read, because a plain one could miss the guest whose lock was just waited for.
            $left = (int)$service['places'] - self::taken($this->db->all("SELECT places FROM visits WHERE service_id = ? AND status <> 'cancelled' AND starts < ? AND ends > ? AND id <> ? FOR UPDATE", [(int)$service['id'], $to, $from, $except]));
            if ($left < $places) {
                throw new Rejected(($left > 0 ? 'Only ' . $left . ($left === 1 ? ' place is' : ' places are') . ' left at ' : 'No place is left at ') . self::clock($at + $length * $i) . '. Choose another time.', 409);
            }
        }
        return [self::moment($day, $at), self::moment($day, $at + $length * $times)];
    }

    /** A room guest who may put things on their bill. The lock keeps them from checking out meanwhile. */
    private function roomGuest(int $id): ?array
    {
        return $this->db->one("SELECT b.id, b.guest, b.phone, r.number FROM bookings b JOIN rooms r ON r.id = b.room_id WHERE b.id = ? AND b.property_id = ? AND b.status = 'in' AND b.allow_charges = 1 FOR UPDATE OF b", [$id, $this->property]);
    }

    private function add(): string
    {
        $key = requestKey();
        $earlier = $this->db->one('SELECT id FROM visits WHERE property_id = ? AND request_key = ?', [$this->property, $key]);
        if ($earlier) {
            return 'visit&id=' . $earlier['id'];
        }
        $stay = input('booking_id', 10, false) === '' ? null : ($this->roomGuest(positiveId('booking_id')) ?? throw new Rejected('This guest has checked out, or pays for each order.', 409));
        $service = $this->lockService(positiveId('service_id'));
        $places = self::whole('places', 1, 999, 'Check the number of people.');
        $times = self::whole('times', 1, self::MOST_TIMES, 'Check how long they stay.');
        [$starts, $ends] = $this->slot($service, $times, $places);
        $here = input('start', 1, false) === '1';
        $guest = $stay['guest'] ?? (input('guest', 100, false) ?: ($here ? 'Walk-in guest' : throw new Rejected('Write the name of the guest.')));
        $this->db->run('INSERT INTO visits (property_id, service_id, number, request_key, status, starts, ends, times, places, guest, phone, note, booking_id, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$this->property, (int)$service['id'], $this->db->next($this->property, 'visit'), $key, 'booked', $starts, $ends, $times, $places, $guest, input('phone', 30, false) ?: ($stay['phone'] ?? ''), input('note', 200, false), $stay['id'] ?? null, $this->actor]);
        $visit = $this->db->one('SELECT * FROM visits WHERE id = ? FOR UPDATE', [$this->db->id()]);
        $this->log('visit.create', (int)$visit['id']);
        if ($here) {
            return $this->enter($visit, $service, $stay);
        }
        return input('charge', 1, false) === '1' ? $this->next($visit, $this->charge($visit, $service, $stay)) : 'times&service=' . $service['id'] . '&day=' . substr($starts, 0, 10);
    }

    private function start(): string
    {
        $visit = $this->lockVisit('booked');
        $stay = $visit['booking_id'] !== null && $visit['order_id'] === null && input('to', 4, false) !== 'now'
            ? ($this->roomGuest((int)$visit['booking_id']) ?? throw new Rejected('This guest has checked out, or pays for each order. Choose Pays now.', 409)) : null;
        return $this->enter($visit, $this->lockService((int)$visit['service_id']), $stay);
    }

    private function enter(array $visit, array $service, ?array $stay): string
    {
        $id = (int)$visit['id'];
        if (substr($visit['starts'], 0, 10) !== $this->now->format('Y-m-d') || $visit['ends'] <= $this->now->format('Y-m-d H:i:s')) {
            throw new Rejected('This visit is for another time. Move it to a time that is still open today first.', 409);
        }
        [$tag, $kept] = [input('tag', 20, false), input('kept', 200, false)];
        if ($tag !== '' && $this->db->one("SELECT v.id FROM visits v JOIN service_times s ON s.id = v.service_id WHERE s.outlet_id = ? AND v.status = 'in' AND v.tag = ? FOR UPDATE OF v", [(int)$service['outlet_id'], $tag])) {
            throw new Rejected('Locker or tag ' . $tag . ' is in use. Choose another one.', 409);
        }
        $this->db->run("UPDATE visits SET status = 'in', tag = ?, kept = ?, started_by = ?, started_at = UTC_TIMESTAMP() WHERE id = ?", [$tag, $kept, $this->actor, $id]);
        $order = $visit['order_id'] === null ? $this->charge($visit, $service, $stay) : (int)$visit['order_id'];
        $this->log('visit.start', $id);
        return $this->next($visit, $order);
    }

    /** One order for the visit: people times the number of times they booked. */
    private function charge(array $visit, array $service, ?array $stay): int
    {
        $item = $this->db->one('SELECT * FROM catalog_items WHERE id = ? FOR SHARE', [(int)$service['item_id']]);
        $order = Pos::serviceOrder($this->db, $this->property, $this->actor, (int)$service['outlet_id'], $stay['id'] ?? null, mb_substr($stay ? 'Room ' . $stay['number'] . ', ' . $stay['guest'] : $visit['guest'], 0, 60),
            $this->business['currency'], $item, (int)$item['price'], (int)$visit['places'] * (int)$visit['times'], $this->now->format('Y-m-d'), null, $item['name'] . ', ' . substr($visit['starts'], 0, 16));
        $this->db->run('UPDATE visits SET order_id = ? WHERE id = ?', [$order, (int)$visit['id']]);
        $this->log('order.place', $order);
        return $order;
    }

    /** Whoever may take money goes to the unpaid order. Everyone else sees the visit. */
    private function next(array $visit, int $order): string
    {
        $row = $this->db->one('SELECT booking_id, status, total - cancelled_total > paid - refunded AS owed FROM orders WHERE id = ?', [$order]);
        return $this->may('payments.collect') && $row['booking_id'] === null && $row['status'] === 'submitted' && $row['owed'] ? 'order&id=' . $order : 'visit&id=' . $visit['id'];
    }

    private function move(): string
    {
        $visit = $this->lockVisit('booked');
        $service = $this->lockService((int)$visit['service_id']);
        [$starts, $ends] = $this->slot($service, (int)$visit['times'], (int)$visit['places'], (int)$visit['id']);
        $this->db->run('UPDATE visits SET starts = ?, ends = ? WHERE id = ?', [$starts, $ends, (int)$visit['id']]);
        $this->log('visit.move', (int)$visit['id']);
        return 'visit&id=' . $visit['id'];
    }

    private function finish(): string
    {
        $visit = $this->lockVisit('in');
        if ($visit['kept'] !== '' && input('returned', 1, false) !== '1') {
            throw new Rejected('Give back what you are keeping for this guest first: ' . $visit['kept'] . '.', 409);
        }
        $this->db->run("UPDATE visits SET status = 'done', finished_by = ?, finished_at = UTC_TIMESTAMP(), end_note = ? WHERE id = ?", [$this->actor, input('end_note', 200, false), (int)$visit['id']]);
        $this->log('visit.finish', (int)$visit['id']);
        return 'times&service=' . $visit['service_id'];
    }

    /** Frees the places. A charge that was already made stays until its order goes through the normal cancellation. */
    private function cancel(): string
    {
        $visit = $this->lockVisit('booked');
        $this->db->run("UPDATE visits SET status = 'cancelled', end_note = ? WHERE id = ?", [input('reason', 200), (int)$visit['id']]);
        $this->log('visit.cancel', (int)$visit['id']);
        return 'visit&id=' . $visit['id'];
    }

    private function saveService(): string
    {
        $places = self::whole('places', 1, 999, 'Check the number of places.');
        $minutes = self::whole('minutes', 5, 720, 'One time can last from 5 minutes to 12 hours.');
        $opens = self::minutes('opens');
        $closes = self::minutes('closes') ?: 1440;
        if ($opens + $minutes > $closes) {
            throw new Rejected('The service must be open for at least one full time.');
        }
        $active = (int)(input('active', 1, false) === '1');
        if (input('service_id', 10, false) !== '') {
            [$scope, $args] = $this->inScope();
            $id = positiveId('service_id');
            if (!$this->db->one("SELECT s.id FROM service_times s WHERE s.id = ? AND s.property_id = ? AND $scope FOR UPDATE", [$id, $this->property, ...$args])) {
                throw new Rejected('Service not found.', 404);
            }
            $this->db->run('UPDATE service_times SET places = ?, minutes = ?, opens = ?, closes = ?, active = ? WHERE id = ?', [$places, $minutes, $opens, $closes, $active, $id]);
        } else {
            $item = positiveId('item_id');
            $outlet = positiveId('outlet_id');
            if (!isset($this->outlets[$outlet]) || !in_array($item, array_map('intval', array_column($this->candidates(), 'id')), true)) {
                throw new Rejected('Choose a service and the place that gives it.');
            }
            $this->db->run('INSERT INTO service_times (property_id, outlet_id, item_id, places, minutes, opens, closes, active) VALUES (?, ?, ?, ?, ?, ?, ?, 1)', [$this->property, $outlet, $item, $places, $minutes, $opens, $closes]);
            $id = $this->db->id();
        }
        $this->log('service.times', $id);
        return 'timesetup';
    }
}
