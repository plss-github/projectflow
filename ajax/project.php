<?php

use GlpiPlugin\Projectflow\Json;
use GlpiPlugin\Projectflow\Service\ContractService;
use GlpiPlugin\Projectflow\Service\MeetingService;
use GlpiPlugin\Projectflow\Service\ProjectService;
use GlpiPlugin\Projectflow\Service\WeeklyReportService;

Session::checkLoginUser();


function projectflow_json_input(): array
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

function projectflow_json_response(bool $ok, array $data = [], int $status = 200): never
{
    header('Content-Type: application/json; charset=UTF-8', true, $status);
    echo Json::encode(['ok' => $ok] + $data);
    exit;
}

try {
    $input = projectflow_json_input();
    $action = (string)($input['action'] ?? $_GET['action'] ?? '');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        projectflow_json_response(false, ['message' => 'Método não permitido.'], 405);
    }
    // CSRF: GLPI 11 validates the token (X-Glpi-Csrf-Token header) before this script runs.
    $service = new ProjectService();
    if (\GlpiPlugin\Projectflow\Service\ArchiveService::blocksWrite('project', $action, $input)) {
        projectflow_json_response(false, ['message' => 'Projeto arquivado: está só para leitura. Desarquive para editar.'], 403);
    }

    switch ($action) {
        case 'create':
            $id = $service->create($input);
            if (!$id) {
                projectflow_json_response(false, ['message' => 'Não foi possível criar o projeto. Verifique permissões e campos obrigatórios.'], 400);
            }
            projectflow_json_response(true, ['id' => $id, 'url' => PLUGIN_PROJECTFLOW_WEBDIR . '/front/project.php?id=' . $id, 'message' => 'Projeto criado com sucesso.']); // exits (no break needed)

        case 'template_info':
            $data = $service->getTemplateDefaults((int)($input['template_id'] ?? 0));
            if ($data === null) {
                projectflow_json_response(false, ['message' => 'Template não encontrado ou sem acesso.'], 404);
            }
            projectflow_json_response(true, ['template' => $data]); // exits (no break needed)

        case 'template_create':
            $id = $service->createTemplate($input);
            if (!$id) {
                projectflow_json_response(false, ['message' => 'Não foi possível criar o template. Verifique o nome, a entidade e suas permissões.'], 400);
            }
            projectflow_json_response(true, ['id' => $id, 'url' => PLUGIN_PROJECTFLOW_WEBDIR . '/front/project.php?id=' . $id . '#execution', 'message' => 'Template criado.']); // exits (no break needed)

        case 'update':
            $id = (int)($input['id'] ?? 0);
            if ($id <= 0 || !$service->update($id, $input)) {
                projectflow_json_response(false, ['message' => 'Não foi possível atualizar o projeto.'], 400);
            }
            projectflow_json_response(true, ['id' => $id, 'message' => 'Projeto atualizado com sucesso.']); // exits (no break needed)

        case 'archive':
        case 'unarchive':
            $archive = new \GlpiPlugin\Projectflow\Service\ArchiveService();
            $id = (int)($input['id'] ?? 0);
            $res = $action === 'archive' ? $archive->archive($id) : $archive->unarchive($id);
            projectflow_json_response($res['ok'], $res, $res['ok'] ? 200 : 403); // exits (no break needed)

        case 'favorite':
            $id = (int)($input['id'] ?? 0);
            $favorite = $id > 0 ? $service->toggleFavorite($id) : null;
            if ($favorite === null) {
                projectflow_json_response(false, ['message' => 'Projeto não encontrado ou sem acesso.'], 404);
            }
            projectflow_json_response(true, ['favorite' => $favorite]); // exits (no break needed)

        case 'team_add':
            $id = (int)($input['project_id'] ?? 0);
            $type = (string)($input['itemtype'] ?? '');
            $itemId = (int)($input['items_id'] ?? 0);
            if (!$service->addTeamMember($id, $type, $itemId)) {
                projectflow_json_response(false, ['message' => 'Não foi possível adicionar o membro à equipe.'], 400);
            }
            $roleId = (int)($input['roles_id'] ?? 0);
            if ($roleId > 0) {
                $rel = (new ProjectTeam())->find(['projects_id' => $id, 'itemtype' => $type, 'items_id' => $itemId], [], 1);
                if ($rel) {
                    (new \GlpiPlugin\Projectflow\Service\TeamRoleService())->assign($id, (int) array_key_first($rel), $roleId);
                }
            }
            projectflow_json_response(true, ['message' => 'Membro adicionado à equipe.']); // exits (no break needed)

        case 'team_role_set':
            $id = (int)($input['project_id'] ?? 0);
            if (!(new \GlpiPlugin\Projectflow\Service\TeamRoleService())->assign($id, (int)($input['relation_id'] ?? 0), (int)($input['roles_id'] ?? 0))) {
                projectflow_json_response(false, ['message' => 'Não foi possível definir a função.'], 400);
            }
            projectflow_json_response(true, ['message' => 'Função atualizada.']); // exits (no break needed)

        case 'role_save':
            $id = (int)($input['project_id'] ?? 0);
            $roleId = (new \GlpiPlugin\Projectflow\Service\TeamRoleService())->saveRole($id, $input);
            if (!$roleId) {
                projectflow_json_response(false, ['message' => 'Não foi possível salvar a função (nome vazio ou já existente).'], 400);
            }
            projectflow_json_response(true, ['id' => $roleId, 'roles' => (new \GlpiPlugin\Projectflow\Service\TeamRoleService())->listRoles($id), 'message' => 'Função salva.']); // exits (no break needed)

        case 'role_delete':
            $id = (int)($input['project_id'] ?? 0);
            if (!(new \GlpiPlugin\Projectflow\Service\TeamRoleService())->deleteRole($id, (int)($input['role_id'] ?? 0))) {
                projectflow_json_response(false, ['message' => 'Não foi possível excluir a função.'], 400);
            }
            projectflow_json_response(true, ['message' => 'Função excluída.']); // exits (no break needed)

        case 'team_remove':
            $id = (int)($input['project_id'] ?? 0);
            $relationId = (int)($input['relation_id'] ?? 0);
            if (!$service->removeTeamMember($id, $relationId)) {
                projectflow_json_response(false, ['message' => 'Não foi possível remover o membro.'], 400);
            }
            projectflow_json_response(true, ['message' => 'Membro removido.']); // exits (no break needed)


        case 'meeting_add':
            $projectId = (int)($input['project_id'] ?? 0);
            $meetingId = (new MeetingService())->create($projectId, $input);
            if (!$meetingId) {
                projectflow_json_response(false, ['message' => 'Não foi possível registrar a reunião.'], 400);
            }
            projectflow_json_response(true, ['id' => $meetingId,'meetings' => (new MeetingService())->getForProject($projectId),'message' => 'Reunião registrada.']); // exits (no break needed)

        case 'meeting_update':
            $projectId = (int)($input['project_id'] ?? 0);
            if (!(new MeetingService())->update($projectId, (int)($input['meeting_id'] ?? 0), $input)) {
                projectflow_json_response(false, ['message' => 'Não foi possível atualizar a reunião.'], 400);
            }
            projectflow_json_response(true, ['meetings' => (new MeetingService())->getForProject($projectId),'message' => 'Reunião atualizada.']); // exits (no break needed)

        case 'meeting_delete':
            $projectId = (int)($input['project_id'] ?? 0);
            if (!(new MeetingService())->delete($projectId, (int)($input['meeting_id'] ?? 0))) {
                projectflow_json_response(false, ['message' => 'Não foi possível remover a reunião.'], 400);
            }
            projectflow_json_response(true, ['meetings' => (new MeetingService())->getForProject($projectId),'message' => 'Reunião removida.']); // exits (no break needed)

        case 'contract_link':
            $projectId = (int)($input['project_id'] ?? 0);
            if (!(new ContractService())->link($projectId, (int)($input['contract_id'] ?? 0))) {
                projectflow_json_response(false, ['message' => 'Não foi possível vincular o contrato.'], 400);
            }
            projectflow_json_response(true, ['contracts' => (new ContractService())->getForProject($projectId),'message' => 'Contrato vinculado.']); // exits (no break needed)

        case 'contract_unlink':
            $projectId = (int)($input['project_id'] ?? 0);
            if (!(new ContractService())->unlink($projectId, (int)($input['relation_id'] ?? 0))) {
                projectflow_json_response(false, ['message' => 'Não foi possível desvincular o contrato.'], 400);
            }
            projectflow_json_response(true, ['contracts' => (new ContractService())->getForProject($projectId),'message' => 'Contrato desvinculado.']); // exits (no break needed)

        case 'report_generate':
            $projectId = (int)($input['project_id'] ?? 0);
            $report = (new WeeklyReportService())->generate($projectId, $input['week_start'] ?? null, (string)($input['scope'] ?? 'week'));
            if ($report === null) {
                projectflow_json_response(false, ['message' => 'Não foi possível gerar o relatório.'], 400);
            }
            projectflow_json_response(true, ['report' => $report]); // exits (no break needed)

        case 'report_ai':
            $projectId = (int)($input['project_id'] ?? 0);
            try {
                $report = (new \GlpiPlugin\Projectflow\Service\AiReportService())->generate($projectId, (string)($input['scope'] ?? 'week'), $input['week_start'] ?? null, !empty($input['force']));
            } catch (\RuntimeException $e) {
                projectflow_json_response(false, ['message' => $e->getMessage()], 400);
            }
            projectflow_json_response(true, ['report' => $report,'message' => 'Relatório gerado pelo Gemini (' . ($report['ai']['model'] ?? '') . ').']); // exits (no break needed)

        case 'report_save':
            $projectId = (int)($input['project_id'] ?? 0);
            $id = (new WeeklyReportService())->save($projectId, (string)($input['week_start'] ?? ''), (string)($input['content'] ?? ''));
            if (!$id) {
                projectflow_json_response(false, ['message' => 'Não foi possível salvar o relatório.'], 400);
            }
            projectflow_json_response(true, ['id' => $id,'message' => 'Relatório semanal salvo.']); // exits (no break needed)

        case 'cost_add':
            $id = (int)($input['project_id'] ?? 0);
            $costId = $service->addCost($id, $input);
            if (!$costId) {
                projectflow_json_response(false, ['message' => 'Não foi possível adicionar o custo. Verifique os campos e suas permissões.'], 400);
            }
            projectflow_json_response(true, ['id' => $costId, 'costs' => $service->getCosts($id), 'message' => 'Custo adicionado ao projeto.']); // exits (no break needed)

        case 'cost_remove':
            $id = (int)($input['project_id'] ?? 0);
            $costId = (int)($input['cost_id'] ?? 0);
            if (!$service->removeCost($id, $costId)) {
                projectflow_json_response(false, ['message' => 'Não foi possível remover o custo.'], 400);
            }
            projectflow_json_response(true, ['costs' => $service->getCosts($id), 'message' => 'Custo removido.']); // exits (no break needed)

        default:
            projectflow_json_response(false, ['message' => 'Ação inválida.'], 400);
    }
} catch (Throwable $e) {
    Toolbox::logError('[Project Flow] project endpoint: ' . $e->getMessage());
    projectflow_json_response(false, ['message' => 'Ocorreu um erro interno ao processar a solicitação.'], 500);
}
