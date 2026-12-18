<?php

namespace GlpiPlugin\Projectflow\Service;

use Change;
use CommonITILObject;
use Contact;
use Document;
use Document_Item;
use Dropdown;
use Group;
use GlpiPlugin\Projectflow\Config;
use GlpiPlugin\Projectflow\RuleEngine;
use Itil_Project;
use Html;
use Log;
use Problem;
use Project;
use ProjectCost;
use ProjectTask;
use ProjectTeam;
use Session;
use Supplier;
use Ticket;
use User;

class ProjectService
{
    public function __construct(
        private readonly ReferenceService $references = new ReferenceService(),
        private readonly MetaService $meta = new MetaService(),
        private readonly DocumentService $documents = new DocumentService(),
        private readonly WorklogService $worklogs = new WorklogService(),
        private readonly MeetingService $meetings = new MeetingService(),
        private readonly ContractService $contracts = new ContractService(),
    ) {
    }

    public function getAccessibleProjects(int $limit = 250): array
    {
        global $DB;
        if (!Project::canView()) {
            return [];
        }

        $table = Project::getTable();
        $visibility = Project::getVisibilityCriteria();
        $criteria = [
            'SELECT' => ["$table.*"],
            'DISTINCT' => true,
            'FROM' => $table,
            'WHERE' => array_merge(["$table.is_deleted" => 0, "$table.is_template" => 0], getEntitiesRestrictCriteria($table, '', '', true)),
            'ORDERBY' => ["$table.date_mod DESC"],
            'LIMIT' => max(1, min($limit, 1000)),
        ];
        if (!empty($visibility['LEFT JOIN'])) {
            $criteria['LEFT JOIN'] = $visibility['LEFT JOIN'];
        }
        if (!empty($visibility['WHERE'])) {
            $criteria['WHERE'] = array_merge($criteria['WHERE'], $visibility['WHERE']);
        }

        $raw = [];
        $canUpdate = [];
        foreach ($DB->request($criteria) as $row) {
            $project = new Project();
            $project->getFromResultSet($row);
            if ($project->canViewItem()) {
                $raw[] = $row;
                $canUpdate[(int) $row['id']] = $project->canUpdateItem();
            }
        }
        $ids = array_map(static fn($r) => (int) $r['id'], $raw);
        $states = $this->references->getStateMap();
        $metas = $this->meta->getForProjects($ids);
        $favorites = $this->meta->getFavoriteIds();
        $taskStats = $this->getTaskStatsForProjects($ids);

        $projects = [];
        foreach ($raw as $row) {
            $id = (int) $row['id'];
            $projects[] = $this->normalizeProject($row, $states, $metas[$id] ?? [], isset($favorites[$id]), $taskStats[$id] ?? []) + ['can_update' => $canUpdate[$id] ?? false];
        }
        return $projects;
    }

    /**
     * Lightweight, uncapped index of visible projects (id => id/name/code/entity/modes).
     * Used by operational queues, which must not inherit the portfolio display limit.
     *
     * @param int[]|null $onlyIds restrict to these project IDs; null = every visible project
     */
    public function getAccessibleProjectIndex(?array $onlyIds = null, bool $includeArchived = false): array
    {
        $archived = $includeArchived ? [] : ArchiveService::archivedIds();
        global $DB;
        if (!Project::canView()) {
            return [];
        }
        if ($onlyIds !== null) {
            $onlyIds = array_values(array_unique(array_filter(array_map('intval', $onlyIds))));
            if ($onlyIds === []) {
                return [];
            }
        }

        $table = Project::getTable();
        $visibility = Project::getVisibilityCriteria();
        $criteria = [
            'SELECT' => ["$table.*"],
            'DISTINCT' => true,
            'FROM' => $table,
            'WHERE' => array_merge(["$table.is_deleted" => 0, "$table.is_template" => 0], getEntitiesRestrictCriteria($table, '', '', true)),
        ];
        if ($onlyIds !== null) {
            $criteria['WHERE']["$table.id"] = $onlyIds;
        }
        if (!empty($visibility['LEFT JOIN'])) {
            $criteria['LEFT JOIN'] = $visibility['LEFT JOIN'];
        }
        if (!empty($visibility['WHERE'])) {
            $criteria['WHERE'] = array_merge($criteria['WHERE'], $visibility['WHERE']);
        }

        $index = [];
        foreach ($DB->request($criteria) as $row) {
            $project = new Project();
            $project->getFromResultSet($row);
            if (!$project->canViewItem()) {
                continue;
            }
            $id = (int) $row['id'];
            if (isset($archived[$id])) {
                continue;
            }
            $index[$id] = [
                'id' => $id,
                'name' => (string) ($row['name'] ?? ''),
                'code' => (string) ($row['code'] ?? ''),
                'entity_id' => (int) ($row['entities_id'] ?? 0),
                'execution_mode' => 'direct',
                'cost_mode' => 'hours',
            ];
        }
        foreach ($this->meta->getForProjects(array_keys($index)) as $id => $meta) {
            if (!isset($index[$id])) {
                continue;
            }
            $index[$id]['execution_mode'] = in_array(($meta['execution_mode'] ?? ''), ['direct', 'ticket'], true) ? $meta['execution_mode'] : 'direct';
            $index[$id]['cost_mode'] = in_array(($meta['cost_mode'] ?? ''), MetaService::COST_MODES, true) ? $meta['cost_mode'] : 'hours';
        }
        return $index;
    }

    /**
     * Minimal project context for task screens (no worklogs, history, documents, report...).
     */
    public function getProjectSummary(int $id): ?array
    {
        $project = new Project();
        if (!$project->getFromDB($id) || !$project->canViewItem()) {
            return null;
        }
        $meta = $this->meta->getForProject($id);
        return [
            'id' => $id,
            'name' => (string) ($project->fields['name'] ?? ''),
            'code' => (string) ($project->fields['code'] ?? ''),
            'entity_id' => (int) ($project->fields['entities_id'] ?? 0),
            'execution_mode' => (string) ($meta['execution_mode'] ?? 'direct'),
            'cost_mode' => (string) ($meta['cost_mode'] ?? 'hours'),
            'plugin_url' => PLUGIN_PROJECTFLOW_WEBDIR . '/front/project.php?id=' . $id,
            'can_update' => $project->can($id, UPDATE),
        ];
    }

    /** Project fields + Project Flow data, without the heavy workspace parts (reports, AI). */
    public function getProjectCore(int $id): ?array
    {
        $project = new Project();
        if (!$project->getFromDB($id) || !$project->canViewItem()) {
            return null;
        }
        $taskStats = $this->getTaskStatsForProjects([$id])[$id] ?? [];
        $data = $this->normalizeProject($project->fields, $this->references->getStateMap(), $this->meta->getForProject($id), false, $taskStats);
        $data['can_update'] = $project->can($id, UPDATE);
        return $data;
    }

    public function getProject(int $id): ?array
    {
        $project = new Project();
        if (!$project->getFromDB($id) || !$project->canViewItem()) {
            return null;
        }
        $states = $this->references->getStateMap();
        $taskStats = $this->getTaskStatsForProjects([$id])[$id] ?? [];
        $data = $this->normalizeProject($project->fields, $states, $this->meta->getForProject($id), isset($this->meta->getFavoriteIds()[$id]), $taskStats);
        $data['can_update'] = $project->can($id, UPDATE);
        $data['is_template'] = !empty($project->fields['is_template']);
        $data['template_name'] = (string) ($project->fields['template_name'] ?? '');
        $data['native_url'] = Project::getFormURLWithID($id);
        $data['team'] = $this->getTeam($id);
        $data['itil_items'] = $this->getItilItems($id);
        $data['hours'] = $this->worklogs->getSummary($id);
        $budgetMinutes = max(0, (int) ($data['hours_budget_minutes'] ?? 0));
        $usedMinutes = max(0, (int) ($data['hours']['total_minutes'] ?? 0));
        $remainingMinutes = max(0, $budgetMinutes - $usedMinutes);
        $data['hours_budget'] = [
            'minutes' => $budgetMinutes,
            'label' => WorklogService::formatMinutes($budgetMinutes),
            'remaining_minutes' => $remainingMinutes,
            'remaining_label' => WorklogService::formatMinutes($remainingMinutes),
            'consumed_percent' => $budgetMinutes > 0 ? min(999, (int) round(($usedMinutes / $budgetMinutes) * 100)) : null,
            'overrun_minutes' => max(0, $usedMinutes - $budgetMinutes),
            'overrun_label' => WorklogService::formatMinutes(max(0, $usedMinutes - $budgetMinutes)),
        ];
        $data['worklogs'] = $this->worklogs->getForProject($id, null, null, 100);
        $data['meetings'] = $this->meetings->getForProject($id);
        $data['contracts'] = $this->contracts->getForProject($id);
        $data['can_view_money'] = $this->canViewMoney($project);
        $data['costs'] = ($data['has_money'] && $data['can_view_money']) ? $this->getCosts($id) : ['items' => [], 'total' => 0.0, 'total_formatted' => self::brl(0)];
        // "Horas + custo": every hour logged (execution and meetings) is valued at the project's hour rate.
        $rate = ($data['cost_mode'] === 'both') ? (float) $data['hour_rate'] : 0.0;
        $hoursValue = round(($usedMinutes / 60) * $rate, 2);
        $plannedValue = round(($budgetMinutes / 60) * $rate, 2);
        $data['finance'] = [
            'valued_hours' => $data['cost_mode'] === 'both',
            'rate' => $rate, 'rate_formatted' => self::brl($rate),
            'hours_value' => $hoursValue, 'hours_value_formatted' => self::brl($hoursValue),
            'planned_value' => $plannedValue, 'planned_value_formatted' => self::brl($plannedValue),
            'extra_total' => (float) $data['costs']['total'], 'extra_total_formatted' => $data['costs']['total_formatted'],
            'total' => round($hoursValue + (float) $data['costs']['total'], 2),
            'total_formatted' => self::brl(round($hoursValue + (float) $data['costs']['total'], 2)),
        ];
        if ($rate > 0) {
            foreach ($data['worklogs'] as &$log) {
                $v = round(((int) ($log['minutes'] ?? 0) / 60) * $rate, 2);
                $log['value'] = $v;
                $log['value_formatted'] = self::brl($v);
            }
            unset($log);
        }
        $data['documents'] = $this->getDocuments($id);
        $data['can_add_cost'] = $data['can_update'] && $data['has_money'] && $data['can_view_money'];
        // Custos lançados nas tarefas que aguardam a gestão (aba Aprovações).
        $data['cost_approvals'] = ($data['has_money'] && $data['can_view_money'] && empty($data['is_template']))
            ? (new TaskCostService($this->meta, $this))->forProject($id)
            : null;
        $data['can_add_document'] = $data['can_update'] && Document::canCreate();
        $data['history'] = $this->getHistory($project);
        $data['counts'] = $this->getRelatedCounts($id, (int) ($taskStats['total'] ?? 0)) + ['meetings' => count($data['meetings'])];
        return $data;
    }

    public function create(array $input, bool $asTemplate = false): int|false
    {
        if (!Session::haveRight(Project::$rightname, CREATE)) {
            return false;
        }
        $name = mb_substr(trim(strip_tags((string) ($input['name'] ?? ''))), 0, 255);
        if ($name === '') {
            return false;
        }

        $entityId = (int) ($input['entities_id'] ?? Session::getActiveEntity());
        if (!Session::haveAccessToEntity($entityId, true)) {
            return false;
        }
        $stateId = (int) ($input['projectstates_id'] ?? Config::int('default_project_state_id', 0));
        if ($stateId <= 0) {
            $stateId = $this->firstOpenStateId();
        }
        if (!$this->validState($stateId)) {
            return false;
        }
        $start = $this->date($input['plan_start_date'] ?? null);
        $end = $this->date($input['plan_end_date'] ?? null);
        if (!$this->validRange($start, $end)) {
            return false;
        }

        $override = [
            'name' => $name,
            'code' => mb_substr(trim(strip_tags((string) ($input['code'] ?? ''))), 0, 255),
            'entities_id' => $entityId,
            'users_id' => (int) ($input['users_id'] ?? Session::getLoginUserID()),
            'groups_id' => (int) ($input['groups_id'] ?? 0),
            'projectstates_id' => $stateId,
            'projecttypes_id' => (int) ($input['projecttypes_id'] ?? 0),
            'priority' => $this->priority($input['priority'] ?? 3),
            'plan_start_date' => $start,
            'plan_end_date' => $end,
            'content' => mb_substr(trim(strip_tags((string) ($input['content'] ?? ''))), 0, 10000),
            'is_recursive' => !empty($input['is_recursive']) ? 1 : 0,
            'auto_percent_done' => !empty($input['auto_percent_done']) ? 1 : 0,
        ];
        $stateMap = $this->references->getStateMap();
        $override['percent_done'] = ($stateId && ($stateMap[$stateId]['is_finished'] ?? false)) ? 100 : 0;

        if ($asTemplate) {
            $override['template_name'] = $name;
        }

        // Business rules: the Project Flow fields are visible to the criteria, and the rule
        // actions are applied at the end (after this method saves its own data).
        $ruleSource = (int) ($input['template_id'] ?? 0);
        $ruleSourceMeta = (!$asTemplate && $ruleSource > 0) ? $this->meta->getForProject($ruleSource) : [];
        $override['_pf_defer_rules'] = 1;
        $override['_pf_meta'] = ['template_id' => $asTemplate ? 0 : $ruleSource];
        foreach (['portfolio', 'risk_level', 'health', 'execution_mode', 'cost_mode'] as $metaKey) {
            $metaValue = $input[$metaKey] ?? ($ruleSourceMeta[$metaKey] ?? null);
            if ($metaValue !== null && $metaValue !== '') {
                $override['_pf_meta'][$metaKey] = (string) $metaValue;
            }
        }

        // Projects are created from a template; a template may also copy a regular project.
        $sourceId = (int) ($input[$asTemplate ? 'source_project_id' : 'template_id'] ?? 0);
        $sourceMeta = [];
        if ($sourceId > 0) {
            $source = new Project();
            if (!$source->getFromDB($sourceId) || !$source->canViewItem()) {
                return false;
            }
            if (!$asTemplate && empty($source->fields['is_template'])) {
                return false;
            }
            // GLPI 11.0.4 - 11.0.7 (glpi-project/glpi#23423): cloning a project re-clones the subtasks
            // into the SOURCE (the template), duplicating them at every use. Snapshot its tasks first.
            $sourceTaskIds = $this->projectTaskIds($sourceId);
            $projectId = $source->clone($override, true, $asTemplate);
            $this->removeCloneDuplicates($sourceId, $sourceTaskIds);
            if ($projectId) {
                $taskMap = $this->copyClonedTaskMetas($sourceId, (int) $projectId);
                (new TeamRoleService())->copyFromProject($sourceId, (int) $projectId);
                // Tasks unchecked in the "Novo projeto" form are not kept in the new project.
                if (!$asTemplate && !empty($input['template_tasks_filtered'])) {
                    $keep = array_values(array_filter(array_map('intval', explode(',', (string) ($input['template_task_ids'] ?? '')))));
                    $this->removeUncheckedTemplateTasks($taskMap, $keep);
                }
            }
            $sourceMeta = $this->meta->getForProject($sourceId);
            unset($sourceMeta['id'], $sourceMeta['projects_id'], $sourceMeta['date_mod']);
        } else {
            if ($asTemplate) {
                $override['is_template'] = 1;
            }
            $projectId = (new Project())->add($override);
        }

        if (!$projectId) {
            return false;
        }
        $projectId = (int) $projectId;
        $this->ensureMember($projectId, User::class, (int) Session::getLoginUserID());
        if ((int) ($override['users_id'] ?? 0) > 0) {
            $this->ensureMember($projectId, User::class, (int) $override['users_id']);
        }
        if ((int) ($override['groups_id'] ?? 0) > 0) {
            $this->ensureMember($projectId, Group::class, (int) $override['groups_id']);
        }
        if (trim((string) ($input['hour_rate'] ?? '')) === '' && !empty($sourceMeta['hour_rate'])) {
            $input['hour_rate'] = (string) $sourceMeta['hour_rate'];
        }
        if (trim((string) ($input['hours_budget_hours'] ?? '')) === '' && !empty($sourceMeta['hours_budget_minutes'])) {
            $input['hours_budget_hours'] = (string) (((int) $sourceMeta['hours_budget_minutes']) / 60);
        }
        $this->meta->save($projectId, [
            'execution_mode' => $input['execution_mode'] ?? ($sourceMeta['execution_mode'] ?? Config::get('default_execution_mode', 'direct')),
            'cost_mode' => $input['cost_mode'] ?? ($sourceMeta['cost_mode'] ?? Config::get('default_cost_mode', 'hours')),
        ] + $input + $sourceMeta);
        $this->repairClonedTaskStates($projectId);
        if (!empty($input['roles']) && is_array($input['roles'])) {
            (new TeamRoleService())->createFromInput($projectId, $input['roles']);
        }
        $this->createInitialTasks($projectId, (array) ($input['tasks'] ?? []));
        RuleEngine::finalizeAll('task');
        RuleEngine::finalize('project', $projectId);
        return (int) $projectId;
    }

    /**
     * Create a native project template (Project with is_template = 1) with the same fields as a
     * project. It can start empty or copy an existing project/template (tasks, team, relations),
     * and may receive its first tasks in the same request (`tasks[]`).
     */
    public function createTemplate(array $input): int|false
    {
        return $this->create($input, true);
    }

    public function update(int $projectId, array $input): bool
    {
        $project = new Project();
        if (!$project->getFromDB($projectId) || !$project->can($projectId, UPDATE)) {
            return false;
        }
        $payload = ['id' => $projectId];

        if (array_key_exists('name', $input)) {
            $name = mb_substr(trim(strip_tags((string) $input['name'])), 0, 255);
            if ($name === '') {
                return false;
            }
            $payload['name'] = $name;
        }
        if (array_key_exists('code', $input)) {
            $payload['code'] = mb_substr(trim(strip_tags((string) $input['code'])), 0, 255);
        }
        if (array_key_exists('content', $input)) {
            $payload['content'] = mb_substr(trim(strip_tags((string) $input['content'])), 0, 10000);
        }
        if (array_key_exists('comment', $input)) {
            $payload['comment'] = mb_substr(trim(strip_tags((string) $input['comment'])), 0, 10000);
        }
        if (array_key_exists('priority', $input)) {
            $payload['priority'] = $this->priority($input['priority']);
        }
        foreach (['users_id','groups_id','projecttypes_id'] as $field) {
            if (array_key_exists($field, $input)) {
                $payload[$field] = max(0, (int) $input[$field]);
            }
        }
        if (array_key_exists('projectstates_id', $input)) {
            $stateId = (int) $input['projectstates_id'];
            if (!$this->validState($stateId)) {
                return false;
            }
            $payload['projectstates_id'] = $stateId;
        }
        if (array_key_exists('percent_done', $input)) {
            $payload['percent_done'] = max(0, min(100, (int) $input['percent_done']));
        }
        if (array_key_exists('auto_percent_done', $input)) {
            $payload['auto_percent_done'] = !empty($input['auto_percent_done']) ? 1 : 0;
        }
        if (array_key_exists('plan_start_date', $input)) {
            $payload['plan_start_date'] = $this->date($input['plan_start_date']);
        }
        if (array_key_exists('plan_end_date', $input)) {
            $payload['plan_end_date'] = $this->date($input['plan_end_date']);
        }
        $start = $payload['plan_start_date'] ?? ($project->fields['plan_start_date'] ?? null);
        $end = $payload['plan_end_date'] ?? ($project->fields['plan_end_date'] ?? null);
        if (!$this->validRange($start, $end)) {
            return false;
        }

        $payload['_pf_defer_rules'] = 1;
        $payload['_pf_meta'] = array_intersect_key($input, array_flip(['portfolio', 'risk_level', 'health', 'execution_mode', 'cost_mode']));
        $ok = (bool) $project->update($payload);
        if ($ok) {
            $this->meta->save($projectId, $input);
            $managerId = (int) ($payload['users_id'] ?? ($project->fields['users_id'] ?? 0));
            $groupId = (int) ($payload['groups_id'] ?? ($project->fields['groups_id'] ?? 0));
            if ($managerId > 0) {
                $this->ensureMember($projectId, User::class, $managerId);
            }
            if ($groupId > 0) {
                $this->ensureMember($projectId, Group::class, $groupId);
            }
            RuleEngine::finalize('project', $projectId);
        }
        return $ok;
    }

    public function toggleFavorite(int $projectId): ?bool
    {
        $project = new Project();
        if (!$project->getFromDB($projectId) || !$project->canViewItem()) {
            return null;
        }
        return $this->meta->toggleFavorite($projectId);
    }

    public function addTeamMember(int $projectId, string $type, int $itemId): bool
    {
        $project = new Project();
        if (!$project->getFromDB($projectId) || !$project->can($projectId, UPDATE)) {
            return false;
        }
        if (!in_array($type, [User::class, Group::class, Supplier::class, Contact::class], true) || $itemId <= 0) {
            return false;
        }
        $member = getItemForItemtype($type);
        if (!$member || !$member->getFromDB($itemId) || !$member->canViewItem()) {
            return false;
        }
        return $this->ensureMember($projectId, $type, $itemId);
    }

    public function removeTeamMember(int $projectId, int $relationId): bool
    {
        $project = new Project();
        if (!$project->getFromDB($projectId) || !$project->can($projectId, UPDATE)) {
            return false;
        }
        $relation = new ProjectTeam();
        if (!$relation->getFromDB($relationId) || (int) $relation->fields['projects_id'] !== $projectId) {
            return false;
        }
        $ok = (bool) $relation->delete(['id' => $relationId]);
        if ($ok) {
            (new TeamRoleService())->forgetRelation($relationId);
        }
        return $ok;
    }

    public function getDashboardStats(array $projects): array
    {
        $stats = ['total' => count($projects), 'active' => 0, 'overdue' => 0, 'attention' => 0, 'completed' => 0, 'favorites' => 0, 'my_tasks' => 0];
        foreach ($projects as $p) {
            if ($p['is_finished']) {
                $stats['completed']++;
            } else {
                $stats['active']++;
            }
            if ($p['is_overdue']) {
                $stats['overdue']++;
            }
            if (in_array($p['health_effective'], ['attention','critical'], true)) {
                $stats['attention']++;
            }
            if ($p['is_favorite']) {
                $stats['favorites']++;
            }
        }
        if (ProjectTask::canView()) {
            $stats['my_tasks'] = count(ProjectTask::getActiveProjectTaskIDsForUser([(int) Session::getLoginUserID()]));
        }
        return $stats;
    }

    public function getTeam(int $projectId): array
    {
        $team = ProjectTeam::getTeamFor($projectId, true);
        $items = [];
        $labels = [User::class => 'Usuário', Group::class => 'Grupo', Supplier::class => 'Fornecedor', Contact::class => 'Contato'];
        foreach ($team as $type => $members) {
            foreach ($members as $member) {
                $items[] = [
                'relation_id' => (int) $member['id'], 'type' => $type, 'type_label' => $labels[$type] ?? $type,
                'id' => (int) $member['items_id'], 'name' => $member['display_name'] ?? $member['name'] ?? ('#' . $member['items_id']),
                ];
            }
        }
        $roles = (new TeamRoleService())->rolesForRelations(array_column($items, 'relation_id'));
        // Per member: tasks executed in this project and hours logged (execution + meetings).
        global $DB;
        $taskCount = [];
        foreach (
            $DB->request([
            'SELECT' => ['glpi_projecttaskteams.itemtype', 'glpi_projecttaskteams.items_id', 'glpi_projecttaskteams.projecttasks_id'],
            'FROM' => 'glpi_projecttaskteams',
            'INNER JOIN' => ['glpi_projecttasks' => ['ON' => ['glpi_projecttaskteams' => 'projecttasks_id', 'glpi_projecttasks' => 'id']]],
            'WHERE' => ['glpi_projecttasks.projects_id' => $projectId, 'glpi_projecttasks.is_deleted' => 0],
            ]) as $r
        ) {
            $taskCount[$r['itemtype'] . '#' . $r['items_id']][(int) $r['projecttasks_id']] = true;
        }
        $minutes = [];
        if ($DB->tableExists('glpi_plugin_projectflow_worklogs')) {
            foreach ($DB->request(['SELECT' => ['users_id', 'minutes'], 'FROM' => 'glpi_plugin_projectflow_worklogs', 'WHERE' => ['projects_id' => $projectId]]) as $r) {
                $minutes[(int) $r['users_id']] = ($minutes[(int) $r['users_id']] ?? 0) + (int) $r['minutes'];
            }
        }
        $project = new Project();
        $managerId = $project->getFromDB($projectId) ? (int) ($project->fields['users_id'] ?? 0) : 0;
        foreach ($items as &$it) {
            $it['role'] = $roles[$it['relation_id']] ?? null;
            $it['tasks_count'] = count($taskCount[$it['type'] . '#' . $it['id']] ?? []);
            $m = $it['type'] === User::class ? (int) ($minutes[$it['id']] ?? 0) : 0;
            $it['minutes'] = $m;
            $it['hours_label'] = WorklogService::formatMinutes($m);
            $it['is_manager'] = $it['type'] === User::class && $it['id'] === $managerId;
            $words = preg_split('/\s+/', trim((string) $it['name'])) ?: [];
            $it['initials'] = mb_strtoupper(mb_substr($words[0] ?? '?', 0, 1) . (count($words) > 1 ? mb_substr((string) end($words), 0, 1) : mb_substr($words[0] ?? '', 1, 1)));
        }
        unset($it);
        return $items;
    }

    public function getItilItems(int $projectId): array
    {
        global $DB;
        $result = [];
        foreach ($DB->request(['FROM' => Itil_Project::getTable(), 'WHERE' => ['projects_id' => $projectId], 'ORDERBY' => ['id DESC']]) as $relation) {
            $type = $relation['itemtype'];
            if (!in_array($type, [Ticket::class, Change::class, Problem::class], true) || !class_exists($type)) {
                continue;
            }
            $item = new $type();
            if (!$item->getFromDB((int) $relation['items_id']) || !$item->canViewItem()) {
                continue;
            }
            $status = (int) ($item->fields['status'] ?? 0);
            $result[] = ['type' => $type, 'type_label' => $type::getTypeName(1), 'id' => (int) $item->fields['id'], 'name' => $item->fields['name'] ?? ('#' . $item->fields['id']), 'status' => method_exists($type, 'getStatusName') ? $type::getStatusName($status) : (string) $status, 'url' => $type::getFormURLWithID((int) $item->fields['id'])];
        }
        return $result;
    }

    public function getCosts(int $projectId): array
    {
        global $DB;
        $project = new Project();
        if (!$project->getFromDB($projectId) || !$project->canViewItem() || !$this->canViewMoney($project) || !MetaService::costModeHasMoney((string) ($this->meta->getForProject($projectId)['cost_mode'] ?? 'hours'))) {
            return ['items' => [], 'total' => 0.0, 'total_formatted' => self::brl(0)];
        }

        $items = [];
        $total = 0.0;
        $rowsCost = iterator_to_array($DB->request([
            'FROM' => ProjectCost::getTable(),
            'WHERE' => ['projects_id' => $projectId],
            'ORDERBY' => ['begin_date DESC', 'id DESC'],
        ]), false);
        $origins = TaskCostService::originOf(array_column($rowsCost, 'id'));
        foreach ($rowsCost as $row) {
            $origin = $origins[(int) $row['id']] ?? null;
            $cost = (float) ($row['cost'] ?? 0);
            $total += $cost;
            $items[] = [
                'id' => (int) $row['id'],
                'name' => $origin ? (string) preg_replace('/^#\d+ · /u', '', (string) $row['name']) : (string) (($row['name'] ?? '') ?: ('Custo #' . $row['id'])),
                'begin_date' => $row['begin_date'] ?? null,
                'end_date' => $row['end_date'] ?? null,
                'cost' => $cost,
                'cost_formatted' => self::brl($cost),
                'budgets_id' => (int) ($row['budgets_id'] ?? 0),
                'budget' => !empty($row['budgets_id']) ? Dropdown::getDropdownName('glpi_budgets', (int) $row['budgets_id']) : '',
                'comment' => $origin ? ('Lançado por ' . $origin['user_name'] . ' na tarefa e aprovado pela gestão.') : trim((string) ($row['comment'] ?? '')),
                'task_id' => $origin['task_id'] ?? 0,
                'task_url' => $origin ? PLUGIN_PROJECTFLOW_WEBDIR . '/front/task.php?id=' . $origin['task_id'] : '',
            ];
        }
        return ['items' => $items, 'total' => $total, 'total_formatted' => self::brl($total)];
    }

    public function addCost(int $projectId, array $input): int|false
    {
        $project = new Project();
        if (!$project->getFromDB($projectId) || !$project->can($projectId, UPDATE) || !$this->canViewMoney($project) || !MetaService::costModeHasMoney((string) ($this->meta->getForProject($projectId)['cost_mode'] ?? 'hours'))) {
            return false;
        }

        $name = mb_substr(trim(strip_tags((string) ($input['name'] ?? ''))), 0, 255);
        if ($name === '') {
            $name = 'Custo do projeto';
        }
        $begin = $this->dateOnly($input['begin_date'] ?? null);
        $end = $this->dateOnly($input['end_date'] ?? null);
        if (!$this->validRange($begin, $end)) {
            return false;
        }

        $cost = new ProjectCost();
        $id = $cost->add([
            'projects_id' => $projectId,
            'name' => $name,
            'begin_date' => $begin,
            'end_date' => $end,
            'cost' => $this->money($input['cost'] ?? 0),
            'budgets_id' => max(0, (int) ($input['budgets_id'] ?? 0)),
            'comment' => mb_substr(trim(strip_tags((string) ($input['comment'] ?? ''))), 0, 10000),
        ]);
        return $id ? (int) $id : false;
    }

    public function removeCost(int $projectId, int $costId): bool
    {
        $project = new Project();
        if (
            !$project->getFromDB($projectId)
            || !$project->can($projectId, UPDATE)
            || !$this->canViewMoney($project)
            || !MetaService::costModeHasMoney((string) ($this->meta->getForProject($projectId)['cost_mode'] ?? 'hours'))
        ) {
            return false;
        }
        $cost = new ProjectCost();
        if (!$cost->getFromDB($costId) || (int) ($cost->fields['projects_id'] ?? 0) !== $projectId) {
            return false;
        }
        return (bool) $cost->delete(['id' => $costId]);
    }

    public function getDocuments(int $projectId): array
    {
        return $this->documents->getForItem(Project::class, $projectId);
    }

    public function getHistory(Project $project, int $limit = 50): array
    {
        if (!Log::canView()) {
            return ['can_view' => false, 'items' => [], 'total' => null];
        }

        $total = countElementsInTable(Log::getTable(), [
            'itemtype' => Project::class,
            'items_id' => (int) $project->getID(),
        ]);
        $items = [];
        foreach (Log::getHistoryData($project, 0, max(1, min($limit, 200))) as $entry) {
            if (empty($entry['display_history'])) {
                continue;
            }
            $change = html_entity_decode(trim(strip_tags((string) ($entry['change'] ?? ''))), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $field = html_entity_decode(trim(strip_tags((string) ($entry['field'] ?? ''))), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $items[] = [
                'id' => (int) ($entry['id'] ?? 0),
                'date_mod' => $entry['date_mod'] ?? null,
                'user_name' => trim((string) ($entry['user_name'] ?? '')) ?: 'Sistema',
                'field' => $field,
                'change' => $change !== '' ? $change : 'Alteração registrada',
            ];
        }
        return ['can_view' => true, 'items' => $items, 'total' => $total];
    }

    public function getRelatedCounts(int $projectId, ?int $knownTaskCount = null): array
    {
        $project = new Project();
        $canViewProject = $project->getFromDB($projectId) && $project->canViewItem();
        $canViewMoney = $canViewProject && $this->canViewMoney($project);
        $visibleTaskCount = !$canViewProject ? 0 : ($knownTaskCount ?? (int) (($this->getTaskStatsForProjects([$projectId])[$projectId]['total'] ?? 0)));
        return [
            'tasks' => $visibleTaskCount,
            'itil' => countElementsInTable(Itil_Project::getTable(), ['projects_id' => $projectId]),
            'documents' => countElementsInTable(Document_Item::getTable(), ['itemtype' => Project::class, 'items_id' => $projectId]),
            'costs' => $canViewMoney ? countElementsInTable(ProjectCost::getTable(), ['projects_id' => $projectId]) : null,
            'history' => Log::canView() ? countElementsInTable(Log::getTable(), ['itemtype' => Project::class, 'items_id' => $projectId]) : null,
        ];
    }

    private function getTaskStatsForProjects(array $projectIds): array
    {
        global $DB;
        if (!$projectIds) {
            return [];
        }
        $stats = [];
        foreach ($projectIds as $id) {
            $stats[(int) $id] = ['total' => 0, 'completed' => 0, 'overdue' => 0, 'milestones' => 0, 'attention' => 0, 'avg_progress' => 0, '_sum' => 0];
        }
        $stateMap = $this->references->getStateMap();
        $rows = [];
        $taskIds = [];
        foreach (
            $DB->request([
            'FROM' => ProjectTask::getTable(),
            'WHERE' => ['projects_id' => $projectIds, 'is_deleted' => 0, 'is_template' => 0],
            ]) as $row
        ) {
            $task = new ProjectTask();
            $task->getFromResultSet($row);
            if (!$task->canViewItem()) {
                continue;
            }
            $rows[] = $row;
            $taskIds[] = (int) $row['id'];
        }
        $metas = $this->meta->getTaskMetas($taskIds);
        foreach ($rows as $row) {
            $projectId = (int) $row['projects_id'];
            if (!isset($stats[$projectId])) {
                continue;
            }
            $percent = (int) $row['percent_done'];
            $stateId = (int) ($row['projectstates_id'] ?? 0);
            $isCompleted = $percent >= 100 || !empty($stateMap[$stateId]['is_finished']);
            $stats[$projectId]['total']++;
            $stats[$projectId]['_sum'] += $percent;
            if ($isCompleted) {
                $stats[$projectId]['completed']++;
            }
            if (!empty($row['is_milestone'])) {
                $stats[$projectId]['milestones']++;
            }
            if (!empty($metas[(int) $row['id']]['attention'])) {
                $stats[$projectId]['attention']++;
            }
            if (!empty($row['plan_end_date']) && strtotime($row['plan_end_date']) < time() && !$isCompleted) {
                $stats[$projectId]['overdue']++;
            }
        }
        foreach ($stats as &$item) {
            $item['avg_progress'] = $item['total'] ? (int) round($item['_sum'] / $item['total']) : 0;
            unset($item['_sum']);
        }
        unset($item);
        return $stats;
    }

    /**
     * Finished / paused / overdue flags and effective health of a project (manual health or the
     * automatic rule). Shared by the full card data and the lightweight portfolio index.
     * @param array{is_finished?:bool,is_paused?:bool} $state
     * @return array{finished:bool,paused:bool,overdue:bool,health:string}
     */
    public static function healthOf(array $state, int $percent, ?string $end, array $meta, array $taskStats): array
    {
        $isFinished = !empty($state['is_finished']) || $percent >= 100;
        $isPaused = !$isFinished && !empty($state['is_paused']);
        // A paused project does not raise delay alerts while it is on hold.
        $isOverdue = !$isFinished && !$isPaused && $end && strtotime($end) < time();
        $health = (string) ($meta['health'] ?? 'auto');
        if (!in_array($health, ['good', 'attention', 'critical'], true)) {
            $days = Config::int('health_due_soon_days', 7);
            if ($isFinished || $isPaused) {
                $health = 'good';
            } elseif ($isOverdue || (($taskStats['overdue'] ?? 0) >= 3)) {
                $health = 'critical';
            } elseif (($taskStats['overdue'] ?? 0) > 0 || ($taskStats['attention'] ?? 0) > 0) {
                $health = 'attention';
            } elseif ($end && strtotime($end) <= strtotime('+' . max(1, $days) . ' days') && $percent < 80) {
                $health = 'attention';
            } else {
                $health = 'good';
            }
        }
        return ['finished' => $isFinished, 'paused' => $isPaused, 'overdue' => (bool) $isOverdue, 'health' => $health];
    }

    /**
     * Full card data for the given visible project ids, in the given order.
     * @param int[] $ids
     */
    public function getProjectsByIds(array $ids): array
    {
        global $DB;
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            return [];
        }
        $rows = [];
        $canUpdate = [];
        foreach ($DB->request(['FROM' => Project::getTable(), 'WHERE' => ['id' => $ids]]) as $row) {
            $project = new Project();
            $project->getFromResultSet($row);
            if (!$project->canViewItem()) {
                continue;
            }
            $rows[(int) $row['id']] = $row;
            $canUpdate[(int) $row['id']] = $project->canUpdateItem();
        }
        $found = array_keys($rows);
        $states = $this->references->getStateMap();
        $metas = $this->meta->getForProjects($found);
        $favorites = $this->meta->getFavoriteIds();
        $taskStats = $this->getTaskStatsForProjects($found);
        $out = [];
        foreach ($ids as $id) {
            if (!isset($rows[$id])) {
                continue;
            }
            $out[] = $this->normalizeProject($rows[$id], $states, $metas[$id] ?? [], isset($favorites[$id]), $taskStats[$id] ?? [])
                + ['can_update' => $canUpdate[$id] ?? false];
        }
        return $out;
    }

    private function normalizeProject(array $row, array $states, array $meta, bool $favorite, array $taskStats): array
    {
        $stateId = (int) ($row['projectstates_id'] ?? 0);
        $effectiveStateId = $stateId > 0 ? $stateId : Config::int('default_project_state_id', $this->firstOpenStateId());
        $state = $states[$effectiveStateId] ?? ['id' => $effectiveStateId,'name' => 'Estado inicial','color' => '#64748b','is_finished' => false];
        $managerId = (int) ($row['users_id'] ?? 0);
        $groupId = (int) ($row['groups_id'] ?? 0);
        $entityId = (int) ($row['entities_id'] ?? 0);
        $start = $row['plan_start_date'] ?? null;
        $end = $row['plan_end_date'] ?? null;
        $percent = max(0, min(100, (int) ($row['percent_done'] ?? 0)));
        ['finished' => $isFinished, 'paused' => $isPaused, 'overdue' => $isOverdue, 'health' => $health] = self::healthOf($state, $percent, $end, $meta, $taskStats);
        $healthConfigured = (string) ($meta['health'] ?? 'auto');
        return [
            'id' => (int)$row['id'],'name' => (string)($row['name'] ?? ''),'code' => (string)($row['code'] ?? ''),'content' => trim(strip_tags((string)($row['content'] ?? ''))),'comment' => trim(strip_tags((string)($row['comment'] ?? ''))),
            'priority' => (int)($row['priority'] ?? 3),'priority_name' => CommonITILObject::getPriorityName((int)($row['priority'] ?? 3)),'percent_done' => $percent,'auto_percent_done' => (bool)($row['auto_percent_done'] ?? false),
            'state' => $state,'is_finished' => $isFinished,'is_paused' => $isPaused,'manager_id' => $managerId,'manager_name' => $managerId ? getUserName($managerId) : 'Não definido','group_id' => $groupId,'group_name' => $groupId ? Dropdown::getDropdownName('glpi_groups', $groupId) : '',
            'projecttypes_id' => (int)($row['projecttypes_id'] ?? 0),'project_type_name' => !empty($row['projecttypes_id']) ? Dropdown::getDropdownName('glpi_projecttypes', (int)$row['projecttypes_id']) : '',
            'entity_id' => $entityId,'entity_name' => $entityId ? Dropdown::getDropdownName('glpi_entities', $entityId) : 'Entidade raiz','is_recursive' => (bool)($row['is_recursive'] ?? false),
            'plan_start_date' => $start,'plan_end_date' => $end,'plan_start_ts' => $start ? strtotime($start) : null,'plan_end_ts' => $end ? strtotime($end) : null,'real_start_date' => $row['real_start_date'] ?? null,'real_end_date' => $row['real_end_date'] ?? null,
            'is_overdue' => $isOverdue,'date_mod' => $row['date_mod'] ?? null,'date_creation' => $row['date_creation'] ?? null,'plugin_url' => PLUGIN_PROJECTFLOW_WEBDIR . '/front/project.php?id=' . (int)$row['id'],
            'is_favorite' => $favorite,'health_configured' => $healthConfigured,'health_effective' => $health,'risk_level' => (string)($meta['risk_level'] ?? 'normal'),'portfolio' => (string)($meta['portfolio'] ?? ''),'sponsor' => (string)($meta['sponsor'] ?? ''),'objective' => (string)($meta['objective'] ?? ''),'execution_mode' => (string)($meta['execution_mode'] ?? 'direct'),'cost_mode' => (string)($meta['cost_mode'] ?? 'hours'),'hours_budget_minutes' => max(0, (int)($meta['hours_budget_minutes'] ?? 0)),'hour_rate' => max(0.0, (float)($meta['hour_rate'] ?? 0)),'hour_rate_formatted' => self::brl(max(0.0, (float)($meta['hour_rate'] ?? 0))),'has_hours' => MetaService::costModeHasHours((string)($meta['cost_mode'] ?? 'hours')),'has_money' => MetaService::costModeHasMoney((string)($meta['cost_mode'] ?? 'hours')),'cost_mode_label' => self::costModeLabel((string)($meta['cost_mode'] ?? 'hours')),'task_stats' => $taskStats + ['total' => 0,'completed' => 0,'overdue' => 0,'milestones' => 0,'attention' => 0,'avg_progress' => 0],
        ];
    }

    /**
     * Create the tasks typed in the creation form (`tasks[n][name|projecttasktypes_id|
     * planned_duration_hours|assignee_user_id|is_milestone|content]`). Rows without a name are
     * ignored; the order of the rows is kept.
     */
    private function createInitialTasks(int $projectId, array $rows): void
    {
        if ($rows === []) {
            return;
        }
        $tasks = new TaskService();
        $count = 0;
        foreach ($rows as $row) {
            if (!is_array($row) || trim((string) ($row['name'] ?? '')) === '') {
                continue;
            }
            if (++$count > 200) {
                break;
            }
            $tasks->create($projectId, [
                'name' => (string) $row['name'],
                'projecttasktypes_id' => (int) ($row['projecttasktypes_id'] ?? 0),
                'planned_duration_hours' => (string) ($row['planned_duration_hours'] ?? '0'),
                'assignee_user_id' => max(0, (int) ($row['assignee_user_id'] ?? 0)),
                'is_milestone' => !empty($row['is_milestone']) ? 1 : 0,
                'content' => (string) ($row['content'] ?? ''),
                'allowed_states' => (string) ($row['allowed_states'] ?? ''),
            ]);
        }
    }

    /**
     * The native clone copies the tasks but not the plugin data of each task (priority, requester,
     * attention, allowed states). Tasks are paired by name (and order among equal names).
     */
    private function copyClonedTaskMetas(int $sourceId, int $projectId): array
    {
        global $DB;
        $list = static function (int $pid) use ($DB): array {
            $rows = [];
            foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => ProjectTask::getTable(), 'WHERE' => ['projects_id' => $pid], 'ORDERBY' => ['id ASC']]) as $row) {
                $rows[] = ['id' => (int) $row['id'], 'name' => (string) $row['name']];
            }
            return $rows;
        };
        $source = $list($sourceId);
        if (!$source) {
            return [];
        }
        $metas = $this->meta->getTaskMetas(array_column($source, 'id'));
        $targets = [];
        $map = [];
        foreach ($list($projectId) as $row) {
            $targets[$row['name']][] = $row['id'];
        }
        foreach ($source as $row) {
            $newId = empty($targets[$row['name']]) ? 0 : (int) array_shift($targets[$row['name']]);
            if ($newId) {
                $map[$row['id']] = $newId;
            }
            if (!$newId || !isset($metas[$row['id']])) {
                continue;
            }
            $m = $metas[$row['id']];
            $this->meta->saveTaskMeta($newId, [
                'requester_users_id' => (int) ($m['requester_users_id'] ?? 0),
                'priority' => (int) ($m['priority'] ?? 3),
                'attention' => (int) ($m['attention'] ?? 0),
                'attention_note' => (string) ($m['attention_note'] ?? ''),
                'allowed_states' => (string) ($m['allowed_states'] ?? ''),
            ]);
        }
        return $map;
    }

    /** @return int[] ids of the tasks of a project (any state). */
    private function projectTaskIds(int $projectId): array
    {
        global $DB;
        $ids = [];
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => ProjectTask::getTable(), 'WHERE' => ['projects_id' => $projectId]]) as $row) {
            $ids[] = (int) $row['id'];
        }
        return $ids;
    }

    /**
     * Guard against glpi-project/glpi#23423: tasks that appeared in the source project/template
     * while it was being cloned are copies GLPI wrongly put there. They are purged (deepest first),
     * so the template keeps exactly the tasks it had. No-op on fixed GLPI versions.
     */
    private function removeCloneDuplicates(int $sourceId, array $before): void
    {
        global $DB;
        // Nothing to duplicate when the source had no tasks. Clones may carry the source's
        // date_creation, so only ids created after the snapshot are considered.
        if (!$before) {
            return;
        }
        $known = array_flip($before);
        $extra = [];
        foreach (
            $DB->request([
            'SELECT' => ['id'],
            'FROM' => ProjectTask::getTable(),
            'WHERE' => ['projects_id' => $sourceId, ['id' => ['>', max($before)]]],
            'ORDER' => ['id DESC'],
            ]) as $row
        ) {
            $id = (int) $row['id'];
            if (!isset($known[$id])) {
                $extra[] = $id;
            }
        }
        if (!$extra) {
            return;
        }
        foreach ($extra as $id) {
            $task = new ProjectTask();
            if ($task->getFromDB($id)) {
                $task->delete(['id' => $id, '_disablenotif' => true], true);
            }
        }
        \Toolbox::logInFile('projectflow', sprintf(
            "Removidas %d tarefa(s) duplicadas pelo GLPI no template/projeto #%d ao criar um projeto a partir dele (glpi-project/glpi#23423).\n",
            count($extra),
            $sourceId
        ));
    }

    /**
     * Removes, from a project just cloned from a template, the tasks the user unchecked.
     * Children of a removed task are kept and moved to the first kept ancestor (or the root).
     */
    private function removeUncheckedTemplateTasks(array $map, array $keepSourceIds): void
    {
        global $DB;
        $remove = [];
        foreach ($map as $sourceId => $newId) {
            if (!in_array((int) $sourceId, $keepSourceIds, true)) {
                $remove[] = (int) $newId;
            }
        }
        if (!$remove) {
            return;
        }
        $parents = [];
        foreach ($DB->request(['SELECT' => ['id', 'projecttasks_id'], 'FROM' => ProjectTask::getTable(), 'WHERE' => ['id' => array_values($map)]]) as $row) {
            $parents[(int) $row['id']] = (int) $row['projecttasks_id'];
        }
        $keptAncestor = static function (int $id) use ($parents, $remove): int {
            $guard = 0;
            while ($id > 0 && in_array($id, $remove, true) && $guard++ < 100) {
                $id = $parents[$id] ?? 0;
            }
            return $id;
        };
        foreach ($parents as $id => $parent) {
            if (in_array($id, $remove, true) || $parent <= 0 || !in_array($parent, $remove, true)) {
                continue;
            }
            $DB->update(ProjectTask::getTable(), ['projecttasks_id' => $keptAncestor($parent)], ['id' => $id]);
        }
        foreach ($remove as $id) {
            $task = new ProjectTask();
            if ($task->getFromDB($id)) {
                $task->delete(['id' => $id], true);
            }
        }
    }

    /**
     * Everything a template defines, to pre-fill the "Novo projeto" form, plus its tasks
     * (so the user picks which ones are created).
     */
    public function getTemplateDefaults(int $templateId): ?array
    {
        $project = new Project();
        if (!$project->getFromDB($templateId) || empty($project->fields['is_template']) || !$project->canViewItem()) {
            return null;
        }
        $f = $project->fields;
        $meta = $this->meta->getForProject($templateId);
        $dt = static fn($v): string => !empty($v) ? date('Y-m-d\\TH:i', strtotime((string) $v)) : '';
        $rate = (float) ($meta['hour_rate'] ?? 0);
        $tasks = [];
        foreach ((new TaskService())->getProjectTasks($templateId) as $t) {
            $tasks[] = [
                'id' => (int) $t['id'], 'name' => (string) $t['name'], 'parent_id' => (int) ($t['parent_id'] ?? 0),
                'type_name' => (string) ($t['type_name'] ?? ''), 'is_milestone' => !empty($t['is_milestone']),
                'planned_hours' => (float) ($t['planned_duration_hours'] ?? 0),
            ];
        }
        return [
            'id' => $templateId,
            'name' => (string) ($f['template_name'] ?: $f['name']),
            'fields' => [
                'code' => (string) ($f['code'] ?? ''),
                'projecttypes_id' => (int) ($f['projecttypes_id'] ?? 0),
                'projectstates_id' => (int) ($f['projectstates_id'] ?? 0),
                'priority' => (int) ($f['priority'] ?? 3),
                'users_id' => (int) ($f['users_id'] ?? 0),
                'groups_id' => (int) ($f['groups_id'] ?? 0),
                'content' => trim(strip_tags((string) ($f['content'] ?? ''))),
                'plan_start_date' => $dt($f['plan_start_date'] ?? null),
                'plan_end_date' => $dt($f['plan_end_date'] ?? null),
                'is_recursive' => !empty($f['is_recursive']),
                'auto_percent_done' => !empty($f['auto_percent_done']),
                'objective' => (string) ($meta['objective'] ?? ''),
                'portfolio' => (string) ($meta['portfolio'] ?? ''),
                'sponsor' => (string) ($meta['sponsor'] ?? ''),
                'health' => (string) ($meta['health'] ?? 'auto'),
                'risk_level' => (string) ($meta['risk_level'] ?? 'normal'),
                'execution_mode' => (string) ($meta['execution_mode'] ?? 'direct'),
                'cost_mode' => (string) ($meta['cost_mode'] ?? 'hours'),
                'hours_budget_hours' => ((int) ($meta['hours_budget_minutes'] ?? 0)) > 0 ? (string) round(((int) $meta['hours_budget_minutes']) / 60, 2) : '',
                'hour_rate' => $rate > 0 ? self::brl($rate) : '',
            ],
            'tasks' => $tasks,
        ];
    }

    private function ensureMember(int $projectId, string $type, int $itemId): bool
    {
        if ($itemId <= 0 || countElementsInTable(ProjectTeam::getTable(), ['projects_id' => $projectId,'itemtype' => $type,'items_id' => $itemId])) {
            return true;
        }
        return (bool) (new ProjectTeam())->add(['projects_id' => $projectId,'itemtype' => $type,'items_id' => $itemId]);
    }
    private function validState(int $id): bool
    {
        return $id > 0 && isset($this->references->getStateMap()[$id]);
    }
    private function firstOpenStateId(): int
    {
        foreach ($this->references->getProjectStates() as $state) {
            if (empty($state['is_finished'])) {
                return (int)$state['id'];
            }
        } foreach ($this->references->getProjectStates() as $state) {
            return (int)$state['id'];
        } return 0;
    }
    private function repairClonedTaskStates(int $projectId): void
    {
        $stateId = Config::int('default_task_state_id', $this->firstOpenStateId());
        if ($stateId <= 0) {
            return;
        } global $DB;
        foreach ($DB->request(['SELECT' => ['id','projectstates_id'],'FROM' => ProjectTask::getTable(),'WHERE' => ['projects_id' => $projectId,'is_deleted' => 0]]) as $row) {
            if ((int)($row['projectstates_id'] ?? 0) > 0) {
                continue;
            } $task = new ProjectTask();
            if ($task->getFromDB((int)$row['id']) && $task->canUpdateItem()) {
                $task->update(['id' => (int)$row['id'],'projectstates_id' => $stateId,'auto_projectstates' => 0]);
            }
        }
    }
    public function canViewMoney(Project $project): bool
    {
        $uid = (int)Session::getLoginUserID();
        if ($uid > 0 && (int)($project->fields['users_id'] ?? 0) === $uid) {
            return true;
        } if (Session::haveRight('config', UPDATE)) {
            return true;
        } if (method_exists($project, 'isInTheManagerGroup') && $project->isInTheManagerGroup()) {
            return true;
        } return false;
    }
    private function priority(mixed $v): int
    {
        return max(1, min(6, (int) $v));
    }
    /** Brazilian money format (1.234,56), independent of the user's GLPI number format. */
    public static function brl(float|int|string|null $value): string
    {
        return number_format((float) $value, 2, ',', '.');
    }

    public static function costModeLabel(string $mode): string
    {
        return match ($mode) {
            'money' => 'Custo financeiro', 'both' => 'Horas + custo', default => 'Contabilização por horas'
        };
    }

    private function money(mixed $value): float
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return 0.0;
        }
        $raw = preg_replace('/[^0-9,.-]/', '', $raw) ?? '0';
        if (str_contains($raw, ',') && str_contains($raw, '.')) {
            $raw = str_replace('.', '', $raw);
            $raw = str_replace(',', '.', $raw);
        } elseif (str_contains($raw, ',')) {
            $raw = str_replace(',', '.', $raw);
        }
        return max(0.0, round((float) $raw, 4));
    }
    private function date(mixed $v): ?string
    {
        $v = trim((string)$v);
        if ($v === '') {
            return null;
        } $ts = strtotime($v);
        return $ts ? date('Y-m-d H:i:s', $ts) : null;
    }
    private function dateOnly(mixed $v): ?string
    {
        $v = trim((string)$v);
        if ($v === '') {
            return null;
        } $ts = strtotime($v);
        return $ts ? date('Y-m-d', $ts) : null;
    }
    private function validRange(?string $s, ?string $e): bool
    {
        return !$s || !$e || strtotime($e) >= strtotime($s);
    }
}
