<?php

use Glpi\Plugin\Hooks;
use GlpiPlugin\Projectflow\Automation;
use GlpiPlugin\Projectflow\Menu;
use GlpiPlugin\Projectflow\RuleProjectCollection;
use GlpiPlugin\Projectflow\RuleProjectTaskCollection;

if (!defined('GLPI_ROOT')) {
    die('Direct access not allowed');
}

define('PLUGIN_PROJECTFLOW_VERSION', '3.5.6');
define('PLUGIN_PROJECTFLOW_GLPI_MIN', '11.0.0');
define('PLUGIN_PROJECTFLOW_GLPI_MAX', '11.0.99');

define('PLUGIN_PROJECTFLOW_DIR', __DIR__);
define('PLUGIN_PROJECTFLOW_DISPLAY_NAME', 'Pellissari Project');
define('PLUGIN_PROJECTFLOW_AUTHOR', 'Kawan Costa');
define('PLUGIN_PROJECTFLOW_LICENSE', 'Proprietária - uso interno Pellissari e clientes autorizados');
// GLPI 11 exposes plugin resources through the canonical /plugins/<key> URL,
// regardless of whether the plugin is physically installed in plugins/ or marketplace/.
define('PLUGIN_PROJECTFLOW_WEBDIR', ($GLOBALS['CFG_GLPI']['root_doc'] ?? '') . '/plugins/projectflow');

function plugin_init_projectflow(): void
{
    global $PLUGIN_HOOKS, $CFG_GLPI;

    Plugin::registerClass(Automation::class);
    // Plugin tables used by the Project Flow fields of the native project search.
    $CFG_GLPI['glpiitemtypetables']['glpi_plugin_projectflow_projectmeta'] = \GlpiPlugin\Projectflow\ProjectMetaItem::class;
    $CFG_GLPI['glpiitemtypetables']['glpi_plugin_projectflow_archives'] = \GlpiPlugin\Projectflow\ArchiveItem::class;

    if (!Plugin::isPluginActive('projectflow')) {
        return;
    }

    // Business rules for projects and project tasks, listed in Administração > Regras.
    Plugin::registerClass(RuleProjectCollection::class, ['rulecollections_types' => true]);
    Plugin::registerClass(RuleProjectTaskCollection::class, ['rulecollections_types' => true]);

    // Keep plugin-owned metadata synchronized with native GLPI lifecycle events.
    $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['projectflow'] = [
        ProjectTask::class => 'plugin_projectflow_item_purge',
        Project::class => 'plugin_projectflow_item_purge',
        ProjectCost::class => 'plugin_projectflow_item_purge',
    ];
    // Progress rules (state change / notification by percent) for every task update,
    // whatever the screen: Project Flow, Kanban or native GLPI form.
    $PLUGIN_HOOKS[Hooks::ITEM_UPDATE]['projectflow'] = [
        ProjectTask::class => 'plugin_projectflow_item_update',
    ];
    // Task progress always follows its state, also in GLPI's native task form.
    // A paused project (state flagged "pausa o projeto") sends no native notification.
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_ADD]['projectflow'] = [
        ProjectTask::class => 'plugin_projectflow_pre_task_save',
        Project::class => 'plugin_projectflow_pre_project_save',
    ];
    $PLUGIN_HOOKS[Hooks::PRE_ITEM_UPDATE]['projectflow'] = [
        ProjectTask::class => 'plugin_projectflow_pre_task_save',
        Project::class => 'plugin_projectflow_pre_project_save',
    ];
    // A document attached to a task is also attached to its project (Project Flow or native form).
    // Project / task business rules: actions that need the id of the new item.
    $PLUGIN_HOOKS[Hooks::ITEM_ADD]['projectflow'] = [
        Document_Item::class => 'plugin_projectflow_document_item_add',
        Project::class => 'plugin_projectflow_rules_item_add',
        ProjectTask::class => 'plugin_projectflow_rules_item_add',
    ];

    if (!Session::getLoginUserID()) {
        return;
    }
    // GLPI only refreshes name/author/license stored in glpi_plugins when the version changes; sync
    // them once here so the plugins screen shows them without a version bump/reinstall.
    try {
        $pfInfo = ['name' => PLUGIN_PROJECTFLOW_DISPLAY_NAME, 'author' => PLUGIN_PROJECTFLOW_AUTHOR, 'license' => PLUGIN_PROJECTFLOW_LICENSE];
        $pfStamp = sha1(implode('|', $pfInfo));
        if (
            \GlpiPlugin\Projectflow\Config::get('plugin_info_stamp', '') !== $pfStamp
            && $GLOBALS['DB']->tableExists('glpi_plugin_projectflow_configs')
        ) {
            $GLOBALS['DB']->update('glpi_plugins', $pfInfo, ['directory' => 'projectflow']);
            \GlpiPlugin\Projectflow\Config::set('plugin_info_stamp', $pfStamp);
        }
    } catch (\Throwable) {
    }
    // One-shot: complete tasks that have a single planned date, so they appear in GLPI's planning.
    try {
        if (!\GlpiPlugin\Projectflow\Config::bool('planning_dates_repaired', false) && $GLOBALS['DB']->tableExists('glpi_plugin_projectflow_configs')) {
            include_once PLUGIN_PROJECTFLOW_DIR . '/hook.php';
            if (function_exists('plugin_projectflow_repair_task_planning_dates')) {
                plugin_projectflow_repair_task_planning_dates();
            }
        }
    } catch (\Throwable) {
        // never block GLPI because of this maintenance step
    }

    $replaceNative = plugin_projectflow_replaces_native_projects();
    if ($replaceNative && Project::canView()) {
        // Tools > Projects opens Project Flow; no separate "Project Flow" entry is needed.
        plugin_projectflow_redirect_native_project_list();
    }
    $PLUGIN_HOOKS[Hooks::REDEFINE_MENUS]['projectflow'] = 'plugin_projectflow_redefine_menus';
    // Menu entries/links are cached in the session: rebuild them once per plugin version.
    $menuStamp = PLUGIN_PROJECTFLOW_VERSION . '-menu5';
    if (($_SESSION['projectflow_menu_stamp'] ?? '') !== $menuStamp) {
        unset($_SESSION['glpimenu']);
        $_SESSION['projectflow_menu_stamp'] = $menuStamp;
    }

    $menus = [];
    if (!$replaceNative && Project::canView()) {
        $menus['tools'] = Menu::class;
    }
    // Project tasks are reached only from the portfolio ("Minhas tarefas" button); there is no
    // entry under Assistance.
    if ($menus !== []) {
        $PLUGIN_HOOKS[Hooks::MENU_TOADD]['projectflow'] = $menus;
    }

    // Front controllers register Project Flow assets immediately before
    // rendering the GLPI header. This avoids inspecting every GLPI request
    // and keeps assets scoped to Project Flow screens only.

    if (Session::haveRight('config', UPDATE)) {
        $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['projectflow'] = 'front/config.php';
    }
}

/**
 * Register Project Flow assets for the current rendered page.
 *
 * GLPI 11 exposes files from plugin /public directories through the canonical
 * /plugins/<key>/ URL. Hook paths remain relative to that public directory.
 */
function plugin_projectflow_register_assets(): void
{
    global $PLUGIN_HOOKS;


    // GLPI appends ?v=<plugin version> and serves plugin assets with a 30-day cache. A content
    // stamp in the path makes browsers pick up CSS/JS changes even within the same version.
    $stamp = static function (string $relative): string {
        $file = PLUGIN_PROJECTFLOW_DIR . '/public/' . $relative;
        $meta = @filemtime($file) . '-' . @filesize($file);
        return $relative . '?h=' . substr(sha1($meta), 0, 10);
    };
    $css = $stamp('css/projectflow.css');
    $js = $stamp('js/projectflow.js');

    $PLUGIN_HOOKS[Hooks::ADD_CSS]['projectflow'] ??= [];
    $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['projectflow'] ??= [];

    if (!in_array($css, $PLUGIN_HOOKS[Hooks::ADD_CSS]['projectflow'], true)) {
        $PLUGIN_HOOKS[Hooks::ADD_CSS]['projectflow'][] = $css;
    }
    if (!in_array($js, $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['projectflow'], true)) {
        $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['projectflow'][] = $js;
    }
}

/**
 * Whether Tools > Projects is taken over by Project Flow (config `replace_native_projects_menu`,
 * enabled by default).
 */
function plugin_projectflow_replaces_native_projects(): bool
{
    static $value = null;
    if ($value === null) {
        try {
            $value = \GlpiPlugin\Projectflow\Config::bool('replace_native_projects_menu', true);
        } catch (\Throwable) {
            $value = false;
        }
    }
    return $value;
}

/** Menu sector/item used by Project Flow manager pages for the GLPI header and breadcrumb. */
function plugin_projectflow_header_item(): string
{
    return plugin_projectflow_replaces_native_projects() ? 'project' : Menu::class;
}

/**
 * Point the native Tools > Projects entry to Project Flow. The native list stays reachable
 * through the "Lista nativa" button (URL with query string, which is not redirected).
 */
function plugin_projectflow_redefine_menus(array $menus): array
{
    // Menus cached in session by older versions may still hold removed entries.
    if (isset($menus['helpdesk']['content'])) {
        unset($menus['helpdesk']['content']['glpiplugin\\projectflow\\assistancemenu']);
    }
    if (!plugin_projectflow_replaces_native_projects()) {
        return $menus;
    }
    if (isset($menus['tools']['content'])) {
        unset($menus['tools']['content'][strtolower(Menu::class)]);
    }
    // Only take over a real "Projects" entry. For a profile that cannot view projects GLPI may still
    // create the entry with just the "My tasks" links (no title/page); giving it a page made the menu
    // render an item without title and crash (underlineShortcutLetter(): null given).
    $entry = $menus['tools']['content']['project'] ?? null;
    if (!is_array($entry) || !isset($entry['title']) || !is_string($entry['title']) || $entry['title'] === '' || !Project::canView()) {
        return $menus;
    }
    $page = '/plugins/projectflow/front/index.php';
    $menus['tools']['content']['project']['page'] = $page;
    $menus['tools']['content']['project']['links'] = plugin_projectflow_menu_links(
        (array) ($menus['tools']['content']['project']['links'] ?? [])
    );
    if (($menus['tools']['default'] ?? '') === '/front/project.php') {
        $menus['tools']['default'] = $page;
    }
    return $menus;
}

/**
 * Header shortcuts (Adicionar, Templates, Minhas tarefas, Kanban global) pointing to the Project
 * Flow screens instead of the native ones. Unknown extra links are kept as they are.
 */
function plugin_projectflow_menu_links(array $links = []): array
{
    $base = '/plugins/projectflow/front';
    $out = ['search' => $base . '/index.php'];
    if (Project::canCreate()) {
        $out['add'] = $base . '/index.php?new=1';
        $out['template'] = $base . '/templates.php';
    }
    foreach ($links as $key => $url) {
        if (in_array($key, ['search', 'add', 'template', 'lists', 'summary_kanban'], true)) {
            continue;
        }
        // "Minhas tarefas" (key is an HTML label) -> Project Flow task center
        if (is_string($url) && stripos($url, 'projecttask') !== false) {
            $out[$key] = $base . '/tasks.php?scope=mine';
            continue;
        }
        $out[$key] = $url;
    }
    if (!array_filter(array_keys($out), static fn($k) => str_contains((string) $k, 'ti-eye-check'))) {
        $label = '<i class="ti ti-eye-check" title="Minhas tarefas"></i><span class="d-none d-xxl-block">Minhas tarefas</span>';
        $out[$label] = $base . '/tasks.php?scope=mine';
    }
    if (Project::canView()) {
        $out['<i class="ti ti-layout-dashboard" title="Central do gestor"></i><span class="d-none d-xxl-block">Central do gestor</span>'] = $base . '/manager.php';
    }
    if (!array_filter(array_keys($out), static fn($k) => str_contains((string) $k, 'ti-chart-bar'))) {
        $label = '<i class="ti ti-chart-bar" title="Carga de trabalho"></i><span class="d-none d-xxl-block">Carga de trabalho</span>';
        $out[$label] = $base . '/workload.php';
    }
    $out['summary_kanban'] = $base . '/index.php?view=kanban';
    if (Project::canView()) {
        // After "Kanban global" (array order = header order).
        $out['<i class="ti ti-archive" title="Projetos arquivados"></i><span class="d-none d-xxl-block">Arquivados</span>'] = $base . '/archived.php';
    }
    if (isset($links['lists'])) {
        $out['lists'] = $links['lists'];
    }
    return $out;
}

/**
 * Plain GET of the native project list (menu click, breadcrumb, bookmark without filters)
 * goes to the Project Flow portfolio. Any query string (search criteria, reset, sort...)
 * keeps the native list available.
 */
function plugin_projectflow_redirect_native_project_list(): void
{
    if (PHP_SAPI === 'cli' || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        return;
    }
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    $path = (string) parse_url($uri, PHP_URL_PATH);
    $query = (string) parse_url($uri, PHP_URL_QUERY);
    $root = rtrim((string) ($GLOBALS['CFG_GLPI']['root_doc'] ?? ''), '/');
    if ($query !== '' || $path !== $root . '/front/project.php') {
        return;
    }
    header('Location: ' . PLUGIN_PROJECTFLOW_WEBDIR . '/front/index.php', true, 302);
    exit;
}

/**
 * Render a Project Flow template.
 *
 * GLPI compiles Twig templates by file path and, in production mode, never re-reads the
 * source (`auto_reload` is off; debug mode uses a separate compiled cache). When the plugin
 * files are replaced without a reinstall (Docker volume, git pull, manual copy) - or when the
 * compiled cache cannot be purged by the web user - old screens keep being served outside
 * debug mode.
 *
 * Rendering from the template source makes the compiled cache key depend on the template
 * content: a changed file always produces a fresh compilation, while unchanged templates
 * keep using the normal Twig disk cache.
 */
function plugin_projectflow_display(string $template, array $variables = []): void
{
    $name = '@projectflow/' . $template;
    $path = PLUGIN_PROJECTFLOW_DIR . '/templates/' . basename($template);
    $source = is_file($path) ? file_get_contents($path) : false;
    $renderer = \Glpi\Application\View\TemplateRenderer::getInstance();
    if ($source === false || !method_exists($renderer, 'getEnvironment')) {
        $renderer->display($name, $variables);
        return;
    }
    echo $renderer->getEnvironment()->createTemplate($source, $name)->render($variables);
}

function plugin_version_projectflow(): array
{
    return [
        'name' => PLUGIN_PROJECTFLOW_DISPLAY_NAME,
        'version' => PLUGIN_PROJECTFLOW_VERSION,
        'author' => PLUGIN_PROJECTFLOW_AUTHOR,
        'license' => PLUGIN_PROJECTFLOW_LICENSE,
        'homepage' => '',
        'requirements' => [
            'glpi' => ['min' => PLUGIN_PROJECTFLOW_GLPI_MIN, 'max' => PLUGIN_PROJECTFLOW_GLPI_MAX],
            'php' => ['min' => '8.2'],
        ],
    ];
}

function plugin_projectflow_check_prerequisites(): bool
{
    return version_compare(GLPI_VERSION, PLUGIN_PROJECTFLOW_GLPI_MIN, '>=')
        && version_compare(GLPI_VERSION, PLUGIN_PROJECTFLOW_GLPI_MAX, '<=');
}

function plugin_projectflow_check_config(bool $verbose = false): bool
{
    return true;
}
