<?php

require_login();

$crmTitle = $crmTitle ?? 'Panel CRM';
$user = current_user();
$userName = $user['name'] ?? 'Usuario';
$userRole = $user['role'] ?? 'Administrador';
$parts = preg_split('/\s+/', trim($userName)) ?: [];
$initials = strtoupper(mb_substr($parts[0] ?? 'S', 0, 1) . (isset($parts[1]) ? mb_substr($parts[1], 0, 1) : ''));

/* Notificaciones (tickets recientes) de la campana.
   La campana vive en la cabecera, así que aparece en TODAS las pantallas: sin
   este permiso mostraba el asunto de la avería y el hospital a cualquier rol,
   aunque no pudiera abrir el módulo de tickets. */
$navCanTickets = current_can('tickets.view');
$navHasTickets = $navCanTickets && db(false) && table_exists('tickets');
$navNotifs = !$navCanTickets ? [] : ($navHasTickets
    ? fetch_all("SELECT tickets.id, tickets.subject, tickets.status, tickets.priority, tickets.created_at, clients.name AS client_name FROM tickets LEFT JOIN clients ON clients.id = tickets.client_id ORDER BY tickets.created_at DESC LIMIT 5")
    : [
        ['id' => 267, 'subject' => 'Tomógrafo intermitente, error 8042', 'status' => 'Abierto', 'priority' => 'Alta', 'created_at' => date('Y-m-d H:i:s'), 'client_name' => 'Hospital Metropolitano'],
        ['id' => 258, 'subject' => 'Alarma de presión baja', 'status' => 'Abierto', 'priority' => 'Critica', 'created_at' => date('Y-m-d H:i:s', strtotime('-2 hour')), 'client_name' => 'CAID'],
        ['id' => 263, 'subject' => 'Falla de encendido', 'status' => 'En proceso', 'priority' => 'Alta', 'created_at' => date('Y-m-d H:i:s', strtotime('-5 hour')), 'client_name' => 'Plaza de la Salud'],
    ]);
$navOpenCount = $navHasTickets ? db_count('tickets', "status IN ('Abierto','En proceso')") : count($navNotifs);

// Sidebar live counts
$navHasDb = db(false) && table_exists('clients');
$navCounts = [
    'clientes'     => $navHasDb ? db_count('clients', "status = 'activo'") : 28,
    'equipos'      => $navHasDb ? db_count('equipment') : 152,
    'cotizaciones' => $navHasDb ? db_count('quotes', "status IN ('Borrador','Enviado','Cotizado','Negociacion','Aprobado')") : 18,
    'facturas'     => $navHasDb && table_exists('invoices') ? db_count('invoices', "status = 'Emitida'") : 0,
    'leads'        => $navHasDb && table_exists('leads') ? db_count('leads', "status = 'nuevo'") : 0,
    'tickets'      => $navHasTickets ? db_count('tickets', "status IN ('Abierto','En proceso')") : 6,
];

// Grouped navigation: href => [label, icon, countKey|null, isAlert, capability]
$crmNavGroups = [
    'General' => [
        'index.php' => ['Panel', 'layout-dashboard', null, false, 'panel.view'],
    ],
    'Comercial' => [
        'clientes.php'     => ['Clientes', 'building-2', 'clientes', false, 'clientes.view'],
        'cotizaciones.php' => ['Cotizaciones', 'file-text', 'cotizaciones', false, 'cotizaciones.view'],
        'facturas.php'     => ['Facturación', 'receipt', 'facturas', true, 'facturas.view'],
        'dgii.php'         => ['Formatos DGII', 'file-spreadsheet', null, false, 'dgii.view'],
        'productos.php'    => ['Productos', 'package', null, false, 'productos.view'],
        'leads.php'        => ['Leads', 'inbox', 'leads', false, 'leads.view'],
    ],
    /* Restringido por lista nominal (contabilidad), no por rol: ver rbac.php. */
    'Finanzas' => [
        'cxc.php' => ['Cuentas por cobrar', 'hand-coins', null, false, 'nominal:cartera'],
        'cxp.php' => ['Cuentas por pagar', 'wallet', null, false, 'nominal:cxp'],
    ],
    'Soporte técnico' => [
        'equipos.php' => ['Equipos', 'monitor', 'equipos', false, 'equipos.view'],
        'tickets.php' => ['Tickets', 'life-buoy', 'tickets', true, 'tickets.view'],
        'agenda.php'  => ['Agenda', 'calendar-days', null, false, 'agenda.view'],
    ],
    'Sistema' => [
        'reportes.php'      => ['Reportes', 'bar-chart-3', null, false, 'reportes.view'],
        'usuarios.php'      => ['Usuarios', 'users-round', null, false, 'usuarios.manage'],
        'roles.php'         => ['Roles y permisos', 'shield-check', null, false, 'config.manage'],
        'configuracion.php' => ['Configuración', 'settings', null, false, 'config.manage'],
    ],
];
// Filter by capability; drop any group left empty.
// Ojo: este archivo se incluye desde el ámbito global de cada página, así que las
// variables de trabajo llevan prefijo. Un `$items` aquí pisaba las partidas ya
// cargadas por cotizaciones/facturas y sus tablas salían en blanco.
foreach ($crmNavGroups as $crmNavGroup => $crmNavItems) {
    $crmNavGroups[$crmNavGroup] = array_filter($crmNavItems, fn ($it) => empty($it[4]) || crm_nav_allowed($it[4]));
    if (!$crmNavGroups[$crmNavGroup]) { unset($crmNavGroups[$crmNavGroup]); }
}
unset($crmNavGroup, $crmNavItems);
?>
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= e($crmTitle) ?> | CRM SCH MEDICOS</title>
    <link rel="icon" href="<?= asset('assets/media/cropped-logo_SCH_-removebg-preview-32x32.png') ?>" sizes="32x32">
    <script>(function(){var d=document.documentElement;try{if(localStorage.getItem('crmNav')==='collapsed')d.classList.add('crm-collapsed');}catch(e){}
    /* El tema se resuelve antes del primer pintado: guardado si lo hay,
       y si no, el del sistema. Con defer habria un destello blanco. */
    try{var t=localStorage.getItem('schTema');
    if(!t){t=window.matchMedia&&window.matchMedia('(prefers-color-scheme: dark)').matches?'oscuro':'claro';}
    if(t==='oscuro')d.setAttribute('data-tema','oscuro');}catch(e){}})();</script>
    <link rel="stylesheet" href="<?= asset_v('assets/css/tailwind.css') ?>">
    <script defer src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <link rel="stylesheet" href="<?= asset_v('assets/css/app.css') ?>">
    <link rel="stylesheet" href="<?= asset_v('assets/css/sch.css') ?>">
    <script defer src="<?= asset_v('assets/js/app.js') ?>"></script>
    <script defer src="https://unpkg.com/alpinejs@3.x.x/dist/cdn.min.js"></script>
    <script defer src="https://unpkg.com/lucide@latest"></script>
</head>
<body class="bg-sch-page text-slate-900 crm-sch" x-data="{ nav: false }">
<!--
  TESIS: El CRM es el panel de control de la operación de SCH MEDICOS. Se lee
  como una herramienta financiera moderna: la cifra manda, la variación la
  acompaña, y el detalle está a un clic. Nada decora.
  MUNDO: Un panel que flota sobre un lienzo gris claro. Tarjetas blancas de
  esquina suave (18px), filete casi invisible y sombra corta. Un solo acento:
  el verde #027F31 de las letras del logo, medido del archivo. El bronce
  #6C5E3D de las alas del caduceo es el acento secundario; el rojo solo para
  vencido o crítico.
  HISTORIA: Alguien de SCH abre el CRM y en la primera pantalla ve cuánto se
  facturó, cuánto entró, qué falta por cobrar y qué soporte está abierto.
  PRIMER VIEWPORT: Encabezado con el módulo y su periodo; tira de lecturas con
  cifra grande y cápsula de variación; accesos directos; el gráfico del mes.
  FORMA: Panel financiero moderno, sobre la paleta del logo de SCH.
  ACABADO: sin revisar y sin documentar es sin terminar.
-->
<a href="#contenido" class="skip-link">Saltar al contenido</a>
<div class="crm-shell">
    <header class="crm-topbar">
        <div class="crm-topbar__brand">
            <?= brand_lock('crm') ?>
            <button class="crm-icon-btn lg:hidden" type="button" @click.stop="nav = !nav" :aria-expanded="nav" aria-label="Abrir navegación" aria-controls="crm-sidebar">
                <i data-lucide="menu" class="h-5 w-5"></i>
            </button>
        </div>

        <form action="<?= url('crm/buscar.php') ?>" method="get" class="crm-search" role="search">
            <i data-lucide="search" class="h-4 w-4"></i>
            <input name="q" placeholder="Buscar clientes, equipos, cotizaciones, tickets..." aria-label="Buscar en el CRM">
            <kbd>Ctrl K</kbd>
        </form>

        <div class="crm-topbar__actions" x-data="{ bell: false, user: false }">
            <?php if (current_can('cotizaciones.edit')): ?><a href="<?= url('crm/cotizaciones.php?new=1') ?>" class="crm-top-btn"><i data-lucide="plus" class="h-4 w-4"></i><span>Nueva cotización</span></a><?php endif; ?>
            <?php if (current_can('tickets.edit')): ?><a href="<?= url('crm/tickets.php?new=1') ?>" class="crm-top-btn crm-top-btn--ghost"><i data-lucide="plus" class="h-4 w-4"></i><span>Nuevo ticket</span></a><?php endif; ?>

            <button type="button" class="sch-tema" onclick="schTema()"
                    aria-label="Cambiar entre tema claro y oscuro" title="Cambiar tema">
                <i data-lucide="moon" class="sch-tema__luna"></i>
                <i data-lucide="sun" class="sch-tema__sol"></i>
            </button>

            <?php if ($navCanTickets): /* Sin acceso a tickets la campana no tiene nada que anunciar. */ ?>
            <div class="dash-dd" @click.outside="bell = false">
                <button type="button" class="crm-bell" @click="bell = !bell; user = false" :aria-expanded="bell" aria-label="Notificaciones">
                    <i data-lucide="bell" class="h-5 w-5" aria-hidden="true"></i>
                    <?php if ($navOpenCount > 0): ?><b aria-hidden="true"><?= e((string) min(99, $navOpenCount)) ?></b><?php endif; ?>
                </button>
                <div class="dash-pop dash-pop--wide" x-show="bell" x-transition.origin.top.right x-cloak>
                    <div class="dash-pop__head"><b>Notificaciones</b><span><?= e((string) $navOpenCount) ?> activas</span></div>
                    <hr>
                    <?php foreach ($navNotifs as $n): ?>
                        <?php $pc = in_array($n['priority'] ?? '', ['Critica', 'Alta'], true) ? '#dc2626' : (($n['priority'] ?? '') === 'Media' ? '#d97706' : '#0a7d36'); ?>
                        <a class="dash-noti" href="<?= url('crm/tickets.php?id=' . (int) $n['id']) ?>">
                            <span class="dash-noti__dot" style="background:<?= e($pc) ?>"></span>
                            <span class="dash-noti__body"><b><?= e($n['subject']) ?></b><span><?= e($n['client_name'] ?? 'Cliente') ?> &middot; <?= e($n['status']) ?></span></span>
                            <time><?= e(date('d/m H:i', strtotime($n['created_at'] ?? 'now'))) ?></time>
                        </a>
                    <?php endforeach; ?>
                    <hr>
                    <a class="dash-pop__item" href="<?= url('crm/tickets.php') ?>"><i data-lucide="inbox"></i>Ver todos los tickets</a>
                </div>
            </div>
            <?php endif; ?>

            <div class="dash-dd" @click.outside="user = false">
                <div class="crm-user-chip" role="button" tabindex="0" @click="user = !user; bell = false" @keydown.enter="user = !user" @keydown.space.prevent="user = !user" :aria-expanded="user">
                    <span class="crm-user-chip__avatar"><?= e($initials) ?></span>
                    <span class="crm-user-chip__meta">
                        <b><?= e($userName) ?></b>
                        <small><?= e(ucfirst($userRole)) ?></small>
                    </span>
                    <i data-lucide="chevron-down" class="h-4 w-4"></i>
                </div>
                <div class="dash-pop" x-show="user" x-transition.origin.top.right x-cloak style="min-width:220px">
                    <div class="dash-pop__label">Sesión &middot; <?= e(ucfirst($userRole)) ?></div>
                    <a class="dash-pop__item" href="<?= url('crm/perfil.php') ?>"><i data-lucide="user-round"></i>Mi perfil</a>
                    <?php if (current_can('usuarios.manage')): ?>
                        <a class="dash-pop__item" href="<?= url('crm/usuarios.php') ?>"><i data-lucide="users-round"></i>Usuarios y accesos</a>
                    <?php endif; ?>
                    <?php if (current_can('config.manage')): ?>
                        <a class="dash-pop__item" href="<?= url('crm/configuracion.php') ?>"><i data-lucide="settings"></i>Configuración</a>
                    <?php endif; ?>
                    <a class="dash-pop__item" href="<?= url('index.php') ?>"><i data-lucide="globe"></i>Ver sitio público</a>
                    <hr>
                    <form method="post" action="<?= url('crm/logout.php') ?>">
                        <?= csrf_field() ?>
                        <button type="submit" class="dash-pop__item dash-pop__item--danger" style="width:100%;border:0;background:none;cursor:pointer;text-align:left"><i data-lucide="log-out"></i>Cerrar sesión</button>
                    </form>
                </div>
            </div>
        </div>
    </header>

    <div class="crm-nav-backdrop" x-show="nav" @click="nav = false" x-transition.opacity x-cloak aria-hidden="true"></div>
    <div class="crm-body">
        <aside id="crm-sidebar" class="crm-nav" :class="nav ? 'is-open' : ''" @click.outside="nav = false">
            <div class="crm-nav__top">
                <button type="button" class="crm-nav-collapse" onclick="crmToggleNav()" title="Contraer / expandir menú" aria-label="Contraer o expandir menú">
                    <i data-lucide="panel-left-close" class="crm-nav-collapse__ic crm-nav-collapse__ic--close"></i>
                    <i data-lucide="panel-left-open" class="crm-nav-collapse__ic crm-nav-collapse__ic--open"></i>
                    <span>Contraer menú</span>
                </button>
            </div>
            <nav class="crm-nav__links" aria-label="Navegación del CRM">
                <?php foreach ($crmNavGroups as $groupLabel => $groupItems): ?>
                    <p class="crm-nav__label"><?= e($groupLabel) ?></p>
                    <?php foreach ($groupItems as $href => [$label, $icon, $countKey, $isAlert]): ?>
                        <a href="<?= url('crm/' . $href) ?>" class="<?= e(is_active($href)) ?>" <?= is_active($href) ? 'aria-current="page"' : '' ?> title="<?= e($label) ?>">
                            <i data-lucide="<?= e($icon) ?>" class="h-[18px] w-[18px]"></i>
                            <span><?= e($label) ?></span>
                            <?php if ($countKey && (int) ($navCounts[$countKey] ?? 0) > 0): ?>
                                <span class="crm-nav__count <?= $isAlert ? 'crm-nav__count--alert' : '' ?>"><?= e((string) $navCounts[$countKey]) ?></span>
                            <?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                <?php endforeach; ?>
            </nav>

            <div class="crm-nav__footer">
                <div class="crm-local-card">
                    <p><?= e(APP_LEGAL) ?></p>
                    <span>Santo Domingo, Rep. Dom.</span>
                    <hr>
                    <small>Hora local</small>
                    <strong><?= e(date('H:i')) ?></strong>
                    <span><?= e(date('d/m/Y')) ?></span>
                    <?php if (!empty($user['demo'])): ?>
                        <em><i data-lucide="database" class="h-3 w-3"></i> Modo demo sin MySQL</em>
                    <?php endif; ?>
                </div>
                <form method="post" action="<?= url('crm/logout.php') ?>">
                    <?= csrf_field() ?>
                    <button type="submit" class="crm-logout" title="Cerrar sesión" style="width:100%;border:0;cursor:pointer;font:inherit">
                        <i data-lucide="log-out" class="h-4 w-4"></i><span>Cerrar sesión</span>
                    </button>
                </form>
            </div>
        </aside>

        <div class="crm-content">
            <div class="crm-page-title">
                <h1><?= e($crmTitle) ?></h1>
            </div>

            <?php foreach (flashes() as $i => $item): ?>
                <?php
                /* Un fallo y una advertencia no pueden verse igual: «no se pudo
                   registrar el cobro» y «quedan 3 NCF» pedían cosas distintas y
                   salían con el mismo ámbar. Cada tipo lleva ahora su color, su
                   icono y su papel ARIA — un error se anuncia solo al lector de
                   pantalla; un aviso espera su turno. */
                $fTipo = $item['type'] ?? 'warning';
                [$fClase, $fIcono, $fRol] = match ($fTipo) {
                    'success'         => ['gas-aviso--ok',     'check-circle-2', 'status'],
                    'error', 'danger' => ['gas-aviso--alarma', 'octagon-alert',  'alert'],
                    'info'            => ['gas-aviso--nota',   'info',           'status'],
                    default           => ['',                  'alert-triangle', 'status'],
                };
                ?>
                <div id="flash-crm-<?= $i ?>" class="gas-aviso <?= $fClase ?> mx-4 mt-4 lg:mx-0" role="<?= $fRol ?>"<?= $fRol === 'alert' ? '' : ' aria-live="polite"' ?>>
                    <div class="flex items-center justify-between gap-3">
                        <span class="flex items-center gap-2"><i data-lucide="<?= $fIcono ?>" class="h-4 w-4"></i><?= e($item['message']) ?></span>
                        <button type="button" data-dismiss="#flash-crm-<?= $i ?>" class="rounded p-1 hover:bg-black/5" aria-label="Cerrar mensaje"><i data-lucide="x" class="h-4 w-4"></i></button>
                    </div>
                </div>
            <?php endforeach; ?>

            <main id="contenido" class="crm-main">
