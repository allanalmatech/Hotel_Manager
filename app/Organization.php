<?php
declare(strict_types=1);

namespace Hms;

final class Organization
{
    private Db $db;

    public function __construct(Db $db)
    {
        $this->db = $db;
    }

    public function directory(array $user): array
    {
        $property = (int)$user['property_id'];
        if ($user['outlet_id'] !== null) {
            $outlet = $this->db->one('SELECT * FROM outlets WHERE property_id = ? AND id = ?', [$property, (int)$user['outlet_id']]);
            if ($outlet === null) {
                return ['departments' => [], 'outlets' => []];
            }
            $department = $this->db->one('SELECT * FROM departments WHERE property_id = ? AND id = ?', [$property, (int)$outlet['department_id']]);
            return ['departments' => $department ? [$department] : [], 'outlets' => [$outlet]];
        }
        if ($user['department_id'] !== null) {
            $department = $this->db->one('SELECT * FROM departments WHERE property_id = ? AND id = ?', [$property, (int)$user['department_id']]);
            $outlets = $department ? $this->db->all('SELECT * FROM outlets WHERE property_id = ? AND department_id = ? ORDER BY name',
                [$property, (int)$department['id']]) : [];
            return ['departments' => $department ? [$department] : [], 'outlets' => $outlets];
        }
        return [
            'departments' => $this->db->all('SELECT * FROM departments WHERE property_id = ? ORDER BY name', [$property]),
            'outlets' => $this->db->all('SELECT * FROM outlets WHERE property_id = ? ORDER BY name, id', [$property]),
        ];
    }

    public function readScope(int $property): array
    {
        $scope = input('scope', 12);
        if ($scope === 'property') {
            return [null, null];
        }
        if (!preg_match('/^([do]):([1-9][0-9]{0,9})$/D', $scope, $match) || (int)$match[2] > 4294967295) {
            throw new Rejected('Invalid staff scope.');
        }
        $id = (int)$match[2];
        $table = $match[1] === 'd' ? 'departments' : 'outlets';
        if (!$this->db->one("SELECT id FROM $table WHERE id = ? AND property_id = ?", [$id, $property])) {
            throw new Rejected('The selected location is not available for this property.', 422);
        }
        return $table === 'departments' ? [$id, null] : [null, $id];
    }

    public function write(string $action, int $property): int
    {
        $name = input('location_name', 100);
        switch ($action) {
            case 'create-department':
                $this->db->run('INSERT INTO departments (property_id, name) VALUES (?, ?)', [$property, $name]);
                return $this->db->id();
            case 'create-outlet':
                $department = positiveId('department_id');
                if (!$this->db->one('SELECT id FROM departments WHERE id = ? AND property_id = ?', [$department, $property])) {
                    throw new Rejected('The selected department is not available for this property.', 422);
                }
                $this->db->run('INSERT INTO outlets (property_id, department_id, name) VALUES (?, ?, ?)', [$property, $department, $name]);
                return $this->db->id();
            case 'rename-department':
            case 'rename-outlet':
                $table = $action === 'rename-department' ? 'departments' : 'outlets';
                $id = positiveId('location_id');
                if (!$this->db->one("SELECT id FROM $table WHERE id = ? AND property_id = ?", [$id, $property])) {
                    throw new Rejected('Location not found.', 404);
                }
                $this->db->run("UPDATE $table SET name = ? WHERE id = ? AND property_id = ?", [$name, $id, $property]);
                return $id;
            default:
                throw new Rejected('Unknown location action.', 404);
        }
    }
}
