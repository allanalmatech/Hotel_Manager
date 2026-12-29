<?php
declare(strict_types=1);

namespace Hms;

/** Products, services, categories and outlet stock. */
final class Catalog
{
    public const ICONS = ['bed', 'food', 'drink', 'spa', 'laundry', 'car', 'event', 'gym', 'bag', 'service'];
    public const UNITS = ['each', 'session', 'hour', 'day', 'night', 'person', 'trip', 'kg'];
    private const STARTERS = [
        'Accommodation' => 'bed', 'Restaurant' => 'food', 'Bar & drinks' => 'drink', 'Room service' => 'service',
        'Sauna & spa' => 'spa', 'Gym & pool' => 'gym', 'Laundry' => 'laundry', 'Conference & events' => 'event',
        'Transport' => 'car', 'Shop' => 'bag',
    ];
    private Db $db;
    private Books $books;
    /** What a stock change is worth goes to one of these accounts. */
    private const COUNTERPART = ['opening' => Books::OWNER, 'received' => Books::STOCK_BOUGHT, 'sale' => Books::GOODS_SOLD, 'returned' => Books::GOODS_SOLD,
        'damaged' => Books::STOCK_LOST, 'count' => Books::STOCK_LOST, 'cost' => Books::STOCK_LOST];

    public function __construct(Db $db)
    {
        $this->db = $db;
        $this->books = new Books($db);
    }

    public function categories(int $property): array
    {
        return $this->db->all('SELECT * FROM catalog_categories WHERE property_id = ? ORDER BY name', [$property]);
    }

    /** Every item for a manager, or only a person's own suggestions. */
    public function items(int $property, ?int $creator = null): array
    {
        $items = $this->db->all('SELECT i.*, c.name AS category, u.name AS creator FROM catalog_items i JOIN catalog_categories c ON c.id = i.category_id
            JOIN users u ON u.id = i.created_by WHERE i.property_id = ?' . ($creator === null ? '' : ' AND i.created_by = ?') . ' ORDER BY c.name, i.name',
            $creator === null ? [$property] : [$property, $creator]);
        $outlets = [];
        foreach ($this->db->all('SELECT item_id, outlet_id FROM catalog_item_outlets WHERE property_id = ?', [$property]) as $row) {
            $outlets[$row['item_id']][] = (int)$row['outlet_id'];
        }
        foreach ($items as &$item) {
            $item['outlets'] = $outlets[$item['id']] ?? [];
        }
        return $items;
    }

    /** Active items sellable at one outlet, with the stock on hand there. */
    public function menu(int $property, int $outlet): array
    {
        return $this->db->all('SELECT i.*, c.name AS category, c.icon, COALESCE(b.quantity, 0) AS stock
            FROM catalog_items i JOIN catalog_categories c ON c.id = i.category_id AND c.active = 1
            LEFT JOIN stock_balances b ON b.item_id = i.id AND b.outlet_id = ?
            WHERE i.property_id = ? AND i.active = 1 AND i.approval = \'approved\' AND ' . self::SOLD_AT . ' ORDER BY i.favorite DESC, i.name', [$outlet, $property, $outlet]);
    }

    /** Room types are sold by booking them, never from the till. */
    public const SOLD_AT = 'NOT EXISTS (SELECT 1 FROM room_types y WHERE y.item_id = i.id) AND NOT EXISTS (SELECT 1 FROM service_times z WHERE z.item_id = i.id AND z.active = 1) AND (NOT EXISTS (SELECT 1 FROM catalog_item_outlets x WHERE x.item_id = i.id)
        OR EXISTS (SELECT 1 FROM catalog_item_outlets x WHERE x.item_id = i.id AND x.outlet_id = ?))';

    public function stock(int $property, array $outletIds): array
    {
        if (!$outletIds) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($outletIds), '?'));
        return $this->db->all("SELECT o.id AS outlet_id, o.name AS outlet, i.id AS item_id, i.name, i.unit, COALESCE(b.quantity, 0) AS quantity
            FROM catalog_items i JOIN outlets o ON o.property_id = i.property_id AND o.id IN ($marks)
            LEFT JOIN stock_balances b ON b.item_id = i.id AND b.outlet_id = o.id
            WHERE i.property_id = ? AND i.track_stock = 1 AND i.active = 1 AND i.approval = 'approved'
                AND (b.item_id IS NOT NULL OR NOT EXISTS (SELECT 1 FROM catalog_item_outlets x WHERE x.item_id = i.id)
                    OR EXISTS (SELECT 1 FROM catalog_item_outlets x WHERE x.item_id = i.id AND x.outlet_id = o.id))
            ORDER BY o.name, i.name", [...$outletIds, $property]);
    }

    /** Waiting requests first, then the latest decisions. */
    public function requests(int $property, array $outletIds, ?int $requester = null): array
    {
        if (!$outletIds) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($outletIds), '?'));
        $args = [$property, ...$outletIds];
        if ($requester !== null) {
            $args[] = $requester;
        }
        return $this->db->all("SELECT r.*, i.name AS item, o.name AS outlet, u.name AS requester, d.name AS reviewer FROM stock_requests r
            JOIN catalog_items i ON i.id = r.item_id JOIN outlets o ON o.id = r.outlet_id JOIN users u ON u.id = r.requested_by
            LEFT JOIN users d ON d.id = r.decided_by WHERE r.property_id = ? AND r.outlet_id IN ($marks)" . ($requester === null ? '' : ' AND r.requested_by = ?') . "
            ORDER BY r.status = 'pending' DESC, r.id DESC LIMIT 50", $args);
    }

    public function image(int $property, int $item): ?string
    {
        return $this->db->one('SELECT m.jpeg FROM catalog_images m JOIN catalog_items i ON i.id = m.item_id WHERE i.property_id = ? AND i.id = ?', [$property, $item])['jpeg'] ?? null;
    }

    public function movements(int $property, array $outletIds): array
    {
        if (!$outletIds) {
            return [];
        }
        $marks = implode(',', array_fill(0, count($outletIds), '?'));
        return $this->db->all("SELECT m.*, i.name AS item, o.name AS outlet, u.name AS actor FROM stock_movements m
            JOIN catalog_items i ON i.id = m.item_id JOIN outlets o ON o.id = m.outlet_id JOIN users u ON u.id = m.actor_id
            WHERE m.property_id = ? AND m.outlet_id IN ($marks) ORDER BY m.id DESC LIMIT 50", [$property, ...$outletIds]);
    }

    /** Runs inside the caller's transaction. Returns the audited record. */
    public function write(string $action, array $user, string $currency, array $outletIds): int
    {
        $property = (int)$user['property_id'];
        $actor = (int)$user['id'];
        switch ($action) {
            case 'save-item':
                return $this->saveItem($user, $currency, $outletIds);
            case 'withdraw-item':
                return $this->withdraw($property, $actor);
            case 'decide-items':
                return $this->decideItems($property, $actor);
            case 'adjust-stock':
                return $this->adjust($property, $actor, $outletIds);
            case 'request-stock':
                [$outlet, $item] = $this->stockTarget($property, $outletIds);
                $this->db->run('INSERT INTO stock_requests (property_id, outlet_id, item_id, quantity, reason, requested_by) VALUES (?, ?, ?, ?, ?, ?)',
                    [$property, $outlet, $item, self::quantity(1), input('note', 200), $actor]);
                return $this->db->id();
            case 'decide-stock':
                return $this->decideStock($property, $actor, $outletIds);
        }
        if ($action === 'add-starter-categories') {
            foreach (self::STARTERS as $name => $icon) {
                $this->db->run('INSERT INTO catalog_categories (property_id, name, icon) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE id = id', [$property, $name, $icon]);
            }
            return $property;
        }
        if ($action === 'save-category') {
            $icon = input('icon', 20);
            if (!in_array($icon, self::ICONS, true)) {
                throw new Rejected('Choose an icon from the list.');
            }
            $fields = [input('category_name', 60), $icon, (int)isset($_POST['active'])];
            if (input('category_id', 10, false) === '') {
                $this->db->run('INSERT INTO catalog_categories (name, icon, active, property_id) VALUES (?, ?, ?, ?)', [...$fields, $property]);
                return $this->db->id();
            }
            $id = positiveId('category_id');
            if (!$this->db->one('SELECT id FROM catalog_categories WHERE id = ? AND property_id = ?', [$id, $property])) {
                throw new Rejected('Category not found.', 404);
            }
            $this->db->run('UPDATE catalog_categories SET name = ?, icon = ?, active = ? WHERE id = ?', [...$fields, $id]);
            return $id;
        }
        throw new Rejected('Unknown action.', 404);
    }

    private function saveItem(array $user, string $currency, array $outletIds): int
    {
        $property = (int)$user['property_id'];
        $actor = (int)$user['id'];
        $manager = Platform::allows($user, 'catalog.manage', $property);
        $category = positiveId('category_id');
        if (!$this->db->one('SELECT id FROM catalog_categories WHERE id = ? AND property_id = ?', [$category, $property])) {
            throw new Rejected('Choose a category for this property.');
        }
        $kind = input('kind', 10);
        $unit = input('unit', 20);
        if (!in_array($kind, ['product', 'service'], true) || !in_array($unit, self::UNITS, true)) {
            throw new Rejected('Choose a type and a unit from the list.');
        }
        $price = Money::input('price', $currency, Money::MAX_PRICE);
        if ($price < 1) {
            throw new Rejected('Enter a selling price above zero.');
        }
        $cost = input('cost', 24, false) === '' ? null : Money::input('cost', $currency, Money::MAX_PRICE);
        $sku = input('sku', 40, false);
        $requested = $_POST['outlets'] ?? [];
        if (!is_array($requested) || count($requested) > 500) {
            throw new Rejected('Invalid outlet selection.');
        }
        $known = array_column($this->db->all('SELECT id FROM outlets WHERE property_id = ?', [$property]), 'id');
        foreach ($requested as $outlet) {
            if (!is_string($outlet) || !in_array((int)$outlet, array_map('intval', $known), true)) {
                throw new Rejected('Invalid outlet selection.');
            }
        }
        if (!$manager) {
            // A suggestion from outlet staff applies to the outlets they work in.
            $requested = $user['department_id'] === null && $user['outlet_id'] === null ? [] : array_map('strval', $outletIds);
        }
        $fields = [$category, $kind, input('item_name', 80), $sku === '' ? null : $sku, $unit, $price, $cost,
            (int)($kind === 'product' && isset($_POST['track_stock'])), (int)($manager && isset($_POST['favorite'])), (int)(!$manager || isset($_POST['active'])),
            $manager ? 'approved' : 'pending', $manager ? $actor : null];
        $previous = null;
        if (input('item_id', 10, false) === '') {
            $this->db->run('INSERT INTO catalog_items (category_id, kind, name, sku, unit, price, cost, track_stock, favorite, active, approval, decided_by, property_id, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [...$fields, $property, $actor]);
            $id = $this->db->id();
            if ($kind === 'product' && isset($_POST['track_stock']) && input('quantity', 6, false) !== '') {
                $outlet = positiveId('opening_outlet');
                if (!in_array($outlet, $outletIds, true)) {
                    throw new Rejected('Choose where the opening stock is kept.');
                }
                $this->move($property, $outlet, $id, self::quantity(0), 'opening', $actor);
            }
        } else {
            $id = positiveId('item_id');
            $previous = $this->db->one('SELECT price, cost, approval, created_by FROM catalog_items WHERE id = ? AND property_id = ? FOR UPDATE', [$id, $property]);
            if (!$previous) {
                throw new Rejected('Item not found.', 404);
            }
            if (!$manager && ((int)$previous['created_by'] !== $actor || $previous['approval'] === 'approved')) {
                throw new Rejected('Only a person who manages products can change an approved item.', 403);
            }
            $this->db->run('UPDATE catalog_items SET category_id = ?, kind = ?, name = ?, sku = ?, unit = ?, price = ?, cost = ?, track_stock = ?, favorite = ?, active = ?, approval = ?, decided_by = ? WHERE id = ?', [...$fields, $id]);
            $this->revalue($property, $id, (int)$cost - (int)$previous['cost'], $actor);
        }
        if (!$previous || (int)$previous['price'] !== $price) {
            $this->db->run('INSERT INTO catalog_prices (item_id, price, actor_id) VALUES (?, ?, ?)', [$id, $price, $actor]);
        }
        $this->db->run('DELETE FROM catalog_item_outlets WHERE item_id = ?', [$id]);
        foreach (array_unique($requested) as $outlet) {
            $this->db->run('INSERT INTO catalog_item_outlets (property_id, item_id, outlet_id) VALUES (?, ?, ?)', [$property, $id, (int)$outlet]);
        }
        $jpeg = self::uploadedImage();
        if ($jpeg !== null) {
            $this->db->run('REPLACE INTO catalog_images (item_id, jpeg) VALUES (?, ?)', [$id, $jpeg]);
            $this->db->run('UPDATE catalog_items SET image_version = image_version + 1 WHERE id = ?', [$id]);
        }
        return $id;
    }

    /** Re-encodes the upload, so only pixels are kept and nothing hidden in the file survives. */
    public static function uploadedImage(string $field = 'image', int $edge = 640): ?string
    {
        $file = $_FILES[$field] ?? null;
        if (!is_array($file) || ($file['error'] ?? null) === UPLOAD_ERR_NO_FILE) {
            return null;
        }
        if (!is_int($file['error'] ?? null) || $file['error'] !== UPLOAD_ERR_OK || $file['size'] > 5000000 || !is_uploaded_file($file['tmp_name'])) {
            throw new Rejected('The picture could not be uploaded. Use a smaller one, up to 5 MB.');
        }
        if (!function_exists('imagecreatefromstring')) {
            throw new Rejected('Pictures need the PHP GD extension on this server.');
        }
        $size = @getimagesize($file['tmp_name']);
        if (!$size || !in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $size[0] * $size[1] > 25000000) {
            throw new Rejected('Use a JPG, PNG or WebP picture of normal size.');
        }
        $source = @imagecreatefromstring((string)file_get_contents($file['tmp_name']));
        if (!$source) {
            throw new Rejected('That picture could not be read.');
        }
        $turn = $size[2] === IMAGETYPE_JPEG && function_exists('exif_read_data') ? [3 => 180, 6 => 270, 8 => 90][(@exif_read_data($file['tmp_name']) ?: [])['Orientation'] ?? 0] ?? 0 : 0;
        if ($turn) {
            $source = imagerotate($source, $turn, 0);
        }
        $scale = min(1, $edge / max(imagesx($source), imagesy($source)));
        $width = max(1, (int)round(imagesx($source) * $scale));
        $height = max(1, (int)round(imagesy($source) * $scale));
        $target = imagecreatetruecolor($width, $height);
        imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));
        ob_start();
        imagejpeg($target, null, 82);
        return (string)ob_get_clean();
    }

    /** A person may remove their own suggestion until it is approved. */
    private function withdraw(int $property, int $actor): int
    {
        $id = positiveId('item_id');
        $item = $this->db->one("SELECT id FROM catalog_items WHERE id = ? AND property_id = ? AND created_by = ? AND approval <> 'approved' FOR UPDATE", [$id, $property, $actor]);
        if (!$item || $this->db->one('SELECT id FROM order_lines WHERE item_id = ? LIMIT 1', [$id])) {
            throw new Rejected('Only your own items that are not approved yet can be removed.', 403);
        }
        // The books keep what was posted, so take the value of this stock out again before its records go.
        $this->books->reverse($property, $actor, array_map('intval', array_column($this->db->all("SELECT e.id FROM journal_entries e JOIN stock_movements m ON m.id = e.source_id
            WHERE e.property_id = ? AND e.source = 'stock' AND m.item_id = ?", [$property, $id]), 'id')), 'stock-undo', $id, 'Stock', 'Suggested item removed');
        foreach (['stock_requests', 'stock_movements', 'stock_balances', 'catalog_images', 'catalog_item_outlets', 'catalog_prices'] as $table) {
            $this->db->run("DELETE FROM $table WHERE item_id = ?", [$id]);
        }
        $this->db->run('DELETE FROM catalog_items WHERE id = ?', [$id]);
        return $id;
    }

    private static function chosen(): array
    {
        $ids = $_POST['ids'] ?? [];
        $decision = input('decision', 10);
        if (!is_array($ids) || !$ids || count($ids) > 200 || !in_array($decision, ['approved', 'rejected'], true)) {
            throw new Rejected('Tick at least one line first.');
        }
        foreach ($ids as $id) {
            if (!is_string($id) || !preg_match('/^[1-9][0-9]{0,9}$/D', $id)) {
                throw new Rejected('Invalid record selection.');
            }
        }
        $ids = array_unique(array_map('intval', $ids));
        sort($ids);
        return [$ids, $decision];
    }

    private function decideItems(int $property, int $actor): int
    {
        [$ids, $decision] = self::chosen();
        foreach ($ids as $id) {
            if ($this->db->run("UPDATE catalog_items SET approval = ?, decided_by = ? WHERE id = ? AND property_id = ? AND approval = 'pending'", [$decision, $actor, $id, $property]) !== 1) {
                throw new Rejected('One of these items was already decided. Reload the page.', 409);
            }
        }
        return $ids[0];
    }

    /** Approval adds the quantity to today's stock, so sales made while the request waited are kept. */
    private function decideStock(int $property, int $actor, array $outletIds): int
    {
        [$ids, $decision] = self::chosen();
        foreach ($ids as $id) {
            $request = $this->db->one("SELECT * FROM stock_requests WHERE id = ? AND property_id = ? AND status = 'pending' FOR UPDATE", [$id, $property]);
            if (!$request || !in_array((int)$request['outlet_id'], $outletIds, true)) {
                throw new Rejected('One of these requests was already decided. Reload the page.', 409);
            }
            $this->db->run('UPDATE stock_requests SET status = ?, decided_by = ?, decided_at = UTC_TIMESTAMP(6) WHERE id = ?', [$decision, $actor, $id]);
            if ($decision === 'approved') {
                $this->move($property, (int)$request['outlet_id'], (int)$request['item_id'], (int)$request['quantity'], 'received', $actor, null, 'Request ' . $id . ': ' . mb_substr($request['reason'], 0, 180));
            }
        }
        return $ids[0];
    }

    private static function quantity(int $least): int
    {
        $quantity = input('quantity', 6);
        if (!preg_match('/^[0-9]{1,6}$/D', $quantity) || (int)$quantity < $least) {
            throw new Rejected('Enter a whole quantity' . ($least ? ' above zero.' : '.'));
        }
        return (int)$quantity;
    }

    /** @return array{int,int} outlet and stock-counted item, both checked against the user's scope */
    private function stockTarget(int $property, array $outletIds): array
    {
        $outlet = positiveId('outlet_id');
        $item = positiveId('item_id');
        if (!in_array($outlet, $outletIds, true)) {
            throw new Rejected('That outlet is outside your work scope.', 403);
        }
        if (!$this->db->one('SELECT id FROM catalog_items WHERE id = ? AND property_id = ? AND track_stock = 1', [$item, $property])) {
            throw new Rejected('Stock is not tracked for that item.', 404);
        }
        return [$outlet, $item];
    }

    /** Receive, write off or count stock. Sales use move() directly. */
    private function adjust(int $property, int $actor, array $outletIds): int
    {
        [$outlet, $item] = $this->stockTarget($property, $outletIds);
        $quantity = self::quantity(0);
        $reason = input('reason', 12);
        $note = input('note', 200, $reason !== 'received');
        $this->db->run('INSERT INTO stock_balances (property_id, outlet_id, item_id, quantity) VALUES (?, ?, ?, 0) ON DUPLICATE KEY UPDATE quantity = quantity', [$property, $outlet, $item]);
        $current = (int)$this->db->one('SELECT quantity FROM stock_balances WHERE outlet_id = ? AND item_id = ? FOR UPDATE', [$outlet, $item])['quantity'];
        $delta = match ($reason) {
            'received' => $quantity,
            'damaged' => -$quantity,
            'count' => $quantity - $current,
            default => throw new Rejected('Choose a reason from the list.'),
        };
        if ($delta === 0 && $reason !== 'count') {
            throw new Rejected('Enter a quantity above zero.');
        }
        $this->move($property, $outlet, $item, $delta, $reason, $actor, null, $note);
        return $item;
    }

    /** A new cost price changes what the stock on the shelf is worth. */
    private function revalue(int $property, int $item, int $change, int $actor): void
    {
        if ($change === 0) {
            return;
        }
        foreach ($this->db->all('SELECT outlet_id, quantity FROM stock_balances WHERE item_id = ? AND quantity > 0 ORDER BY outlet_id FOR SHARE', [$item]) as $row) {
            $this->record($property, (int)$row['outlet_id'], $item, 0, (int)$row['quantity'], 'cost', $actor, null, 'Cost price changed', (int)$row['quantity'] * $change);
        }
    }

    /** The only writer of stock balances: every change leaves a movement and a book entry. Returns the value moved. */
    public function move(int $property, int $outlet, int $item, int $delta, string $reason, int $actor, ?int $order = null, string $note = ''): int
    {
        // Items are locked before stock, the same order as a sale.
        $cost = (int)$this->db->one('SELECT cost FROM catalog_items WHERE id = ? FOR SHARE', [$item])['cost'];
        if ($delta > 0) {
            $this->db->run('INSERT INTO stock_balances (property_id, outlet_id, item_id, quantity) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE quantity = quantity + VALUES(quantity)',
                [$property, $outlet, $item, $delta]);
        } elseif ($delta < 0 && $this->db->run('UPDATE stock_balances SET quantity = quantity + ? WHERE outlet_id = ? AND item_id = ? AND quantity >= ?', [$delta, $outlet, $item, -$delta]) !== 1) {
            $row = $this->db->one('SELECT i.name, COALESCE(b.quantity, 0) AS quantity FROM catalog_items i
                LEFT JOIN stock_balances b ON b.item_id = i.id AND b.outlet_id = ? WHERE i.id = ? FOR UPDATE', [$outlet, $item]);
            throw new Rejected('Only ' . $row['quantity'] . ' left of ' . $row['name'] . '.', 409);
        }
        $balance = $this->db->one('SELECT quantity FROM stock_balances WHERE outlet_id = ? AND item_id = ? FOR UPDATE', [$outlet, $item]);
        $this->record($property, $outlet, $item, $delta, (int)($balance['quantity'] ?? 0), $reason, $actor, $order, $note, $delta * $cost);
        return $delta * $cost;
    }

    private function record(int $property, int $outlet, int $item, int $delta, int $balance, string $reason, int $actor, ?int $order, string $note, int $value): void
    {
        $this->db->run('INSERT INTO stock_movements (property_id, outlet_id, item_id, reason, delta, balance_after, order_id, note, actor_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$property, $outlet, $item, $reason, $delta, $balance, $order, $note, $actor]);
        $movement = $this->db->id();
        if ($value !== 0) {
            $department = $this->books->department($outlet);
            $this->books->post($property, $actor, null, 'stock', $movement, 'Stock', $this->db->one('SELECT name FROM catalog_items WHERE id = ?', [$item])['name'] . ': ' . ($note === '' ? $reason : $note),
                [[Books::STOCK, $value, $department], [self::COUNTERPART[$reason], -$value, $department]]);
        }
    }
}
