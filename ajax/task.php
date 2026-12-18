<?php

use GlpiPlugin\Projectflow\Json;
use GlpiPlugin\Projectflow\Service\ActivityService;
use GlpiPlugin\Projectflow\Service\AssetService;
use GlpiPlugin\Projectflow\Service\MeetingService;
use GlpiPlugin\Projectflow\Service\TaskService;
use GlpiPlugin\Projectflow\Service\WorklogService;

Session::checkLoginUser();


function projectflow_task_json_input(): array
{
    $data = $_POST;
    if (str_contains((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
        $decoded = json_decode((string)file_get_contents('php://input'), true);
        if (is_array($decoded)) {
            $data = $decoded + $data;
        }
    }
    return $data;
}

function projectflow_task_json_response(bool $ok, array $data = [], int $status = 200): never
{
    header('Content-Type: application/json; charset=UTF-8', true, $status);
    echo Json::encode(['ok' => $ok] + $data);
    exit;
}

try {
    $input = projectflow_task_json_input();
    $action = (string)($input['action'] ?? $_GET['action'] ?? '');
    if ($action !== 'get' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        projectflow_task_json_response(false, ['message' => 'Método não permitido.'], 405);
    }
    // CSRF: GLPI 11 validates the token of every POST (X-Glpi-Csrf-Token header) before this script runs.
    $service = new TaskService();
    if (\GlpiPlugin\Projectflow\Service\ArchiveService::blocksWrite('task', $action, $input)) {
        projectflow_task_json_response(false, ['message' => 'Projeto arquivado: está só para leitura. Desarquive para editar.'], 403);
    }

    switch ($action) {
        case 'get':
            $task = $service->getTask((int)($input['id'] ?? $_GET['id'] ?? 0));
            if ($task === null) {
                projectflow_task_json_response(false, ['message' => 'Tarefa não encontrada ou sem acesso.'], 404);
            }
            projectflow_task_json_response(true, ['task' => $task]); // exits (no break needed)

        case 'create':
            $projectId = (int)($input['project_id'] ?? 0);
            if (trim((string)($input['allowed_states'] ?? '')) !== '' && !$service->canManageAllowedStatesOnCreate($projectId, (int)($input['assignee_user_id'] ?? Session::getLoginUserID()))) {
                projectflow_task_json_response(false, ['message' => 'O executor da tarefa não pode definir os estados permitidos. Escolha outro executor ou deixe todos os estados marcados.'], 403);
            }
            $id = $service->create($projectId, $input);
            if (!$id) {
                projectflow_task_json_response(false, ['message' => 'Não foi possível criar a tarefa.'], 400);
            }
            projectflow_task_json_response(true, ['id' => $id, 'message' => 'Tarefa criada com sucesso.']); // exits (no break needed)

        case 'update':
            $id = (int)($input['id'] ?? 0);
            if (
                $id > 0 && array_key_exists('allowed_states', $input) && !$service->canManageAllowedStates($id)
                && \GlpiPlugin\Projectflow\Service\MetaService::normalizeStateIdsForCompare($input['allowed_states']) !== \GlpiPlugin\Projectflow\Service\MetaService::normalizeStateIdsForCompare((new \GlpiPlugin\Projectflow\Service\MetaService())->getAllowedStateIds($id))
            ) {
                projectflow_task_json_response(false, ['message' => 'Somente a gestão do projeto pode alterar os estados permitidos desta tarefa.'], 403);
            }
            if ($id <= 0 || !$service->update($id, $input)) {
                projectflow_task_json_response(false, ['message' => 'Não foi possível atualizar a tarefa.'], 400);
            }
            projectflow_task_json_response(true, ['id' => $id, 'message' => 'Tarefa atualizada.']); // exits (no break needed)

        case 'move':
            $id = (int)($input['id'] ?? 0);
            $state = (int)($input['projectstates_id'] ?? 0);
            if ($id <= 0 || !$service->move($id, $state)) {
                projectflow_task_json_response(false, ['message' => 'Não foi possível mover a tarefa.'], 400);
            }
            projectflow_task_json_response(true, ['id' => $id, 'state' => $state]); // exits (no break needed)

        case 'bulk':
            $ids = array_values(array_filter(array_map('intval', (array)($input['ids'] ?? []))));
            $operation = (string)($input['operation'] ?? '');
            $state = (int)($input['projectstates_id'] ?? 0);
            $projectId = (int)($input['project_id'] ?? 0);
            $updated = $service->bulk($projectId, $ids, $operation, $state);
            projectflow_task_json_response(true, ['updated' => $updated, 'message' => $updated . ' tarefa(s) atualizada(s).']); // exits (no break needed)

        case 'team_add':
            if (!$service->addTaskMember((int)($input['task_id'] ?? 0), (string)($input['itemtype'] ?? ''), (int)($input['items_id'] ?? 0))) {
                projectflow_task_json_response(false, ['message' => 'Não foi possível adicionar o responsável/equipe.'], 400);
            }
            projectflow_task_json_response(true, ['message' => 'Responsável/equipe adicionado.']); // exits (no break needed)

        case 'team_remove':
            if (!$service->removeTaskMember((int)($input['task_id'] ?? 0), (int)($input['relation_id'] ?? 0))) {
                projectflow_task_json_response(false, ['message' => 'Não foi possível remover o membro.'], 400);
            }
            projectflow_task_json_response(true, ['message' => 'Membro removido.']); // exits (no break needed)

        case 'cost_add':
            $res = (new \GlpiPlugin\Projectflow\Service\TaskCostService())->add((int)($input['task_id'] ?? 0), $input);
            projectflow_task_json_response($res['ok'], $res, $res['ok'] ? 200 : 400); // exits (no break needed)

        case 'cost_decide':
            $decision = (string)($input['decision'] ?? '');
            if (!in_array($decision, ['approve', 'reject'], true)) {
                projectflow_task_json_response(false, ['message' => 'Decisão inválida.'], 400);
            }
            $res = (new \GlpiPlugin\Projectflow\Service\TaskCostService())->decide((int)($input['cost_id'] ?? 0), $decision, (string)($input['comment'] ?? ''));
            projectflow_task_json_response($res['ok'], $res, $res['ok'] ? 200 : 403); // exits (no break needed)

        case 'cost_delete':
            $res = (new \GlpiPlugin\Projectflow\Service\TaskCostService())->remove((int)($input['cost_id'] ?? 0));
            projectflow_task_json_response($res['ok'], $res, $res['ok'] ? 200 : 403); // exits (no break needed)

        case 'dependency_add':
            if (!$service->addDependency((int)($input['task_id'] ?? 0), (int)($input['target_id'] ?? 0), (int)($input['type'] ?? 0))) {
                projectflow_task_json_response(false, ['message' => 'Dependência inválida, duplicada ou criaria um ciclo.'], 400);
            }
            projectflow_task_json_response(true, ['message' => 'Dependência adicionada.']); // exits (no break needed)

        case 'dependency_remove':
            if (!$service->removeDependency((int)($input['task_id'] ?? 0), (int)($input['link_id'] ?? 0))) {
                projectflow_task_json_response(false, ['message' => 'Não foi possível remover a dependência.'], 400);
            }
            projectflow_task_json_response(true, ['message' => 'Dependência removida.']); // exits (no break needed)


        case 'activity_add':
            $taskId = (int)($input['task_id'] ?? 0);
            $id = (new ActivityService())->add($taskId, (string)($input['content'] ?? ''));
            if (!$id) {
                projectflow_task_json_response(false, ['message' => 'Não foi possível registrar a atividade.'], 400);
            }
            projectflow_task_json_response(true, ['id' => $id,'activities' => (new ActivityService())->getForTask($taskId),'message' => 'Atividade registrada.']); // exits (no break needed)

        case 'activity_delete':
            $taskId = (int)($input['task_id'] ?? 0);
            if (!(new ActivityService())->delete($taskId, (int)($input['activity_id'] ?? 0))) {
                projectflow_task_json_response(false, ['message' => 'Não foi possível remover a atividade.'], 400);
            }
            projectflow_task_json_response(true, ['activities' => (new ActivityService())->getForTask($taskId),'message' => 'Atividade removida.']); // exits (no break needed)

        case 'worklog_add':
            $taskId = (int)($input['task_id'] ?? 0);
            $id = (new WorklogService())->addTaskLog($taskId, $input);
            if (!$id) {
                projectflow_task_json_response(false, ['message' => 'Informe uma duração válida e verifique suas permissões.'], 400);
            }
            projectflow_task_json_response(true, ['id' => $id,'worklogs' => (new WorklogService())->getForTask($taskId),'message' => 'Horas registradas.']); // exits (no break needed)

        case 'worklog_update':
            $taskId = (int)($input['task_id'] ?? 0);
            if ($taskId <= 0 || !(new WorklogService())->update((int)($input['worklog_id'] ?? 0), $taskId, $input)) {
                projectflow_task_json_response(false, ['message' => 'Não foi possível salvar o lançamento. Informe uma duração válida e verifique se o lançamento é seu.'], 400);
            }
            projectflow_task_json_response(true, ['worklogs' => (new WorklogService())->getForTask($taskId),'message' => 'Lançamento atualizado.']); // exits (no break needed)

        case 'worklog_delete':
            $taskId = (int)($input['task_id'] ?? 0);
            if ($taskId <= 0 || !(new WorklogService())->delete((int)($input['worklog_id'] ?? 0), $taskId)) {
                projectflow_task_json_response(false, ['message' => 'Não foi possível remover o lançamento.'], 400);
            }
            projectflow_task_json_response(true, ['worklogs' => (new WorklogService())->getForTask($taskId),'message' => 'Lançamento removido.']); // exits (no break needed)

        case 'meeting_add':
            $taskId = (int)($input['task_id'] ?? 0);
            $meetingId = (new MeetingService())->createForTask($taskId, $input);
            if (!$meetingId) {
                projectflow_task_json_response(false, ['message' => 'Não foi possível registrar a reunião.'], 400);
            }
            projectflow_task_json_response(true, ['id' => $meetingId, 'meetings' => (new MeetingService())->getForTask($taskId), 'message' => 'Reunião registrada.']); // exits (no break needed)

        case 'meeting_update':
            $taskId = (int)($input['task_id'] ?? 0);
            if (!(new MeetingService())->updateForTask($taskId, (int)($input['meeting_id'] ?? 0), $input)) {
                projectflow_task_json_response(false, ['message' => 'Não foi possível atualizar a reunião.'], 400);
            }
            projectflow_task_json_response(true, ['meetings' => (new MeetingService())->getForTask($taskId), 'message' => 'Reunião atualizada.']); // exits (no break needed)

        case 'meeting_delete':
            $taskId = (int)($input['task_id'] ?? 0);
            if (!(new MeetingService())->deleteForTask($taskId, (int)($input['meeting_id'] ?? 0))) {
                projectflow_task_json_response(false, ['message' => 'Não foi possível remover a reunião.'], 400);
            }
            projectflow_task_json_response(true, ['meetings' => (new MeetingService())->getForTask($taskId), 'message' => 'Reunião removida.']); // exits (no break needed)

        case 'asset_search':
            $taskId = (int)($input['task_id'] ?? 0);
            $items = (new AssetService())->searchForTask($taskId, (string)($input['itemtype'] ?? ''), (string)($input['q'] ?? ''), 20);
            projectflow_task_json_response(true, ['items' => $items]); // exits (no break needed)

        case 'asset_add':
            $taskId = (int)($input['task_id'] ?? 0);
            if (!(new AssetService())->add($taskId, (string)($input['itemtype'] ?? ''), (int)($input['items_id'] ?? 0))) {
                projectflow_task_json_response(false, ['message' => 'Não foi possível vincular o ativo. Confira o item e as permissões.'], 400);
            }
            projectflow_task_json_response(true, ['assets' => (new AssetService())->getForTask($taskId),'message' => 'Ativo vinculado.']); // exits (no break needed)

        case 'asset_remove':
            $taskId = (int)($input['task_id'] ?? 0);
            if (!(new AssetService())->remove($taskId, (int)($input['relation_id'] ?? 0))) {
                projectflow_task_json_response(false, ['message' => 'Não foi possível desvincular o ativo.'], 400);
            }
            projectflow_task_json_response(true, ['assets' => (new AssetService())->getForTask($taskId),'message' => 'Ativo desvinculado.']); // exits (no break needed)

        case 'ticket_create':
            $taskId = (int)($input['task_id'] ?? 0);
            $ticketId = $service->createTicket($taskId, $input);
            if (!$ticketId) {
                projectflow_task_json_response(false, ['message' => 'Não foi possível abrir o chamado a partir da tarefa.'], 400);
            }
            projectflow_task_json_response(true, ['id' => $ticketId, 'task' => $service->getTask($taskId), 'message' => 'Chamado criado e vinculado à tarefa.']); // exits (no break needed)

        case 'ticket_link':
            $taskId = (int)($input['task_id'] ?? 0);
            if (!$service->linkTicket($taskId, (int)($input['ticket_id'] ?? 0))) {
                projectflow_task_json_response(false, ['message' => 'Não foi possível vincular o chamado. Confira o ID e as permissões.'], 400);
            }
            projectflow_task_json_response(true, ['task' => $service->getTask($taskId), 'message' => 'Chamado vinculado à tarefa.']); // exits (no break needed)

        case 'ticket_unlink':
            $taskId = (int)($input['task_id'] ?? 0);
            if (!$service->unlinkTicket($taskId, (int)($input['relation_id'] ?? 0))) {
                projectflow_task_json_response(false, ['message' => 'Não foi possível desvincular o chamado.'], 400);
            }
            projectflow_task_json_response(true, ['task' => $service->getTask($taskId), 'message' => 'Chamado desvinculado da tarefa.']); // exits (no break needed)

        default:
            projectflow_task_json_response(false, ['message' => 'Ação inválida.'], 400);
    }
} catch (Throwable $e) {
    Toolbox::logError('[Project Flow] task endpoint: ' . $e->getMessage());
    projectflow_task_json_response(false, ['message' => 'Ocorreu um erro interno ao processar a solicitação.'], 500);
}
