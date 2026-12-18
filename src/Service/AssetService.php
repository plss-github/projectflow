<?php

namespace GlpiPlugin\Projectflow\Service;

use ProjectTask;
use Session;

class AssetService
{
    private const TABLE = 'glpi_plugin_projectflow_taskassets';
    public const TYPES = [
        'Computer' => 'Computador', 'NetworkEquipment' => 'Equipamento de rede', 'Printer' => 'Impressora',
        'Monitor' => 'Monitor', 'Phone' => 'Telefone', 'Peripheral' => 'Periférico', 'Software' => 'Software',
    ];

    public function getForTask(int $taskId): array
    {
        global $DB;
        $task = new ProjectTask();
        if (!$task->getFromDB($taskId) || !$task->canViewItem() || !$DB->tableExists(self::TABLE)) {
            return [];
        }
        $items = [];
        foreach ($DB->request(['FROM' => self::TABLE,'WHERE' => ['projecttasks_id' => $taskId],'ORDERBY' => ['id DESC']]) as $row) {
            $class = self::assetClass((string)$row['itemtype']);
            if ($class === null) {
                continue;
            }
            $item = new $class();
            if (!$item->getFromDB((int)$row['items_id']) || !$item->canViewItem()) {
                continue;
            }
            $items[] = ['relation_id' => (int)$row['id'],'itemtype' => $class,'type_label' => self::TYPES[$class],'id' => (int)$row['items_id'],'name' => $item->getName(),'url' => $class::getFormURLWithID((int)$row['items_id'])];
        }
        return $items;
    }

    /**
     * Class name of an allowed asset type. The value returned comes from the TYPES allow-list
     * itself, never from the request, so it is safe to instantiate.
     */
    private static function assetClass(string $type): ?string
    {
        foreach (array_keys(self::TYPES) as $class) {
            if ($class === $type && class_exists($class)) {
                return $class;
            }
        }
        return null;
    }

    public function add(int $taskId, string $type, int $itemId): bool
    {
        global $DB;
        $task = new ProjectTask();
        $class = self::assetClass($type);
        if (!$task->getFromDB($taskId) || !$task->canUpdateItem() || $class === null || $itemId <= 0) {
            return false;
        }
        $item = new $class();
        if (!$item->getFromDB($itemId) || !$item->canViewItem()) {
            return false;
        }
        $where = ['projecttasks_id' => $taskId,'itemtype' => $class,'items_id' => $itemId];
        if (countElementsInTable(self::TABLE, $where)) {
            return true;
        }
        return (bool)$DB->insert(self::TABLE, $where + ['users_id' => (int)Session::getLoginUserID(),'date_creation' => date('Y-m-d H:i:s')]);
    }

    public function remove(int $taskId, int $relationId): bool
    {
        global $DB;
        $task = new ProjectTask();
        if (!$task->getFromDB($taskId) || !$task->canUpdateItem()) {
            return false;
        }
        if ($relationId <= 0 || !countElementsInTable(self::TABLE, ['id' => $relationId,'projecttasks_id' => $taskId])) {
            return false;
        }
        return (bool)$DB->delete(self::TABLE, ['id' => $relationId,'projecttasks_id' => $taskId]);
    }


    public function searchForTask(int $taskId, string $type, string $query, int $limit = 20): array
    {
        global $DB;
        $task = new ProjectTask();
        $class = self::assetClass($type);
        if (!$task->getFromDB($taskId) || !$task->canViewItem() || $class === null || !$class::canView()) {
            return [];
        }
        $query = trim($query);
        if ($query === '') {
            return [];
        }
        $limit = max(1, min(50, $limit));
        $table = $class::getTable();

        $match = ["$table.name" => ['LIKE', '%' . $query . '%']];
        if (ctype_digit($query)) {
            $match = ['OR' => [["$table.id" => (int) $query], ["$table.name" => ['LIKE', '%' . $query . '%']]]];
        }
        // Push the cheap visibility filters into SQL (entity scope, trash, templates) so the
        // LIMIT is not consumed by rows the user could never see.
        $where = [$match];
        if ($DB->fieldExists($table, 'is_deleted')) {
            $where["$table.is_deleted"] = 0;
        }
        if ($DB->fieldExists($table, 'is_template')) {
            $where["$table.is_template"] = 0;
        }
        if ($DB->fieldExists($table, 'entities_id')) {
            $where = array_merge($where, getEntitiesRestrictCriteria($table, '', '', $DB->fieldExists($table, 'is_recursive')));
        }

        $items = [];
        $offset = 0;
        $chunk = 50;
        do {
            $batch = 0;
            foreach (
                $DB->request([
                'FROM' => $table,
                'WHERE' => $where,
                'ORDERBY' => ["$table.name ASC", "$table.id ASC"],
                'START' => $offset,
                'LIMIT' => $chunk,
                ]) as $row
            ) {
                $batch++;
                $item = new $class();
                $item->getFromResultSet($row);
                if (!$item->canViewItem()) {
                    continue;
                }
                $name = (string) ($item->getName() ?: (self::TYPES[$class] . ' #' . $row['id']));
                $items[] = [
                    'id' => (int) $row['id'],
                    'name' => $name,
                    'label' => $name . ' · #' . (int) $row['id'],
                    'url' => $class::getFormURLWithID((int) $row['id']),
                ];
                if (count($items) >= $limit) {
                    break 2;
                }
            }
            $offset += $chunk;
        } while ($batch === $chunk && $offset < 1000);
        return $items;
    }

    public function getTypes(): array
    {
        $out = [];
        foreach (self::TYPES as $id => $name) {
            if (class_exists($id)) {
                $out[] = ['id' => $id,'name' => $name];
            }
        } return $out;
    }
}
