<?php
/**
 * Cuentas por pagar: proveedores, sus facturas, los pagos y lo pendiente.
 *
 *   ?vista=pendientes   lo que falta pagar, por vencimiento (por defecto)
 *   ?vista=pagos        pagos realizados (?mes=AAAA-MM, ?proveedor=ID)
 *   ?vista=historial    facturas pagadas y anuladas
 *   ?vista=proveedores  directorio de proveedores
 *
 * Permiso: lista nominal de cuentas por pagar (CRM → Usuarios), no un rol.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_cxp();
verify_csrf();

$hasDb = db(false) !== null;
if ($hasDb) {
    ensure_cxp_schema();
}
$ready = $hasDb && cxp_available();

$vista = in_array($_GET['vista'] ?? '', ['pendientes', 'pagos', 'historial', 'proveedores'], true) ? (string) $_GET['vista'] : 'pendientes';
$fProv = max(0, (int) ($_GET['proveedor'] ?? 0));
$fTramo = array_key_exists((string) ($_GET['tramo'] ?? ''), cx_age_buckets()) ? (string) $_GET['tramo'] : '';
$fPlan = in_array($_GET['plan'] ?? '', ['semana', 'mes', 'sin', 'incumplida'], true) ? (string) $_GET['plan'] : '';
$fVencidas = !empty($_GET['vencidas']);
$fQ = cx_text($_GET['q'] ?? '', 80);
$fMes = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) ($_GET['mes'] ?? '')) ? (string) $_GET['mes'] : date('Y-m');
$query = array_filter(['vista' => $vista === 'pendientes' ? '' : $vista, 'proveedor' => $fProv ?: '', 'tramo' => $fTramo, 'plan' => $fPlan, 'vencidas' => $fVencidas ? '1' : '', 'q' => $fQ, 'mes' => $vista === 'pagos' && $fMes !== date('Y-m') ? $fMes : ''], fn ($v) => $v !== '');
$here = 'crm/cxp.php' . ($query ? '?' . http_build_query($query) : '');
$link = fn (array $over) => url('crm/cxp.php' . (($q = array_filter(array_merge($query, $over), fn ($v) => $v !== '' && $v !== null)) ? '?' . http_build_query($q) : ''));

/* ---- Acciones ------------------------------------------------------------ */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    $id = (int) ($_POST['id'] ?? 0);
    [$ok, $msg] = match ((string) ($_POST['form'] ?? '')) {
        'proveedor' => array_slice(supplier_save($_POST, $id), 0, 2),
        'proveedor_borrar' => supplier_delete($id),
        'factura' => array_slice(payable_save($_POST, $id), 0, 2),
        'pago' => payable_pay($id, $_POST),
        'pago_anular' => payable_payment_void((int) ($_POST['payment_id'] ?? 0), (string) ($_POST['reason'] ?? '')),
        'anular' => payable_void($id, (string) ($_POST['reason'] ?? '')),
        'programar' => payable_schedule($id, valid_date((string) ($_POST['scheduled_pay_date'] ?? '')), (string) ($_POST['note'] ?? '')),
        default => [false, 'Acción no reconocida.'],
    };
    flash($ok ? 'success' : 'error', $msg);
    redirect($here);
}

/* ---- Datos --------------------------------------------------------------- */
$today = date('Y-m-d');
$all = $ready ? cxp_items() : [];
$tot = cx_totals($all);
$rows = cx_filter($all, ['party' => $fProv, 'bucket' => $fTramo, 'plan' => $fPlan, 'overdue' => $fVencidas, 'q' => $fQ]);
$rowsTot = cx_totals($rows);
$hasFilters = $fProv || $fTramo !== '' || $fPlan !== '' || $fVencidas || $fQ !== '';

$due7 = ['n' => 0, 'amount' => 0.0];
foreach ($all as $it) {
    if ($it['days_to_due'] !== null && $it['days_to_due'] >= 0 && $it['days_to_due'] <= 7) {
        $due7['n']++;
        $due7['amount'] += $it['balance_dop'];
    }
}
$paidMonth = $ready ? (float) (fetch_one(
    "SELECT COALESCE(SUM(pp.amount * IF(p.currency = 'USD', GREATEST(p.exchange_rate, 1), 1)), 0) AS s
       FROM payable_payments pp JOIN payables p ON p.id = pp.payable_id
      WHERE pp.paid_at BETWEEN ? AND ?",
    [date('Y-m-01'), date('Y-m-t')]
)['s'] ?? 0) : 0.0;

$suppliers = $ready ? fetch_all(
    "SELECT s.*,
            (SELECT COUNT(*) FROM payables p WHERE p.supplier_id = s.id AND p.status <> 'Anulada') AS n_docs
       FROM suppliers s ORDER BY s.status = 'inactivo', s.name"
) : [];
$supplierBalance = [];
foreach (cx_by_party($all) as $p) {
    $supplierBalance[$p['party_id']] = $p;
}
$activeSuppliers = array_values(array_filter($suppliers, fn ($s) => $s['status'] === 'activo'));
$supplierTerms = [];
foreach ($suppliers as $s) {
    $supplierTerms[(int) $s['id']] = (int) $s['payment_terms_days'];
}

$payments = [];
$history = [];
$payList = [];
if ($ready) {
    if ($vista === 'pagos') {
        $params = [$fMes . '-01', date('Y-m-t', strtotime($fMes . '-01'))];
        $extra = '';
        if ($fProv) {
            $extra = ' AND p.supplier_id = ?';
            $params[] = $fProv;
        }
        $payList = fetch_all(
            "SELECT pp.*, p.doc_number, p.ncf, p.currency, p.exchange_rate, p.concept, s.name AS s_name, u.name AS u_name
               FROM payable_payments pp
               JOIN payables p ON p.id = pp.payable_id
               JOIN suppliers s ON s.id = p.supplier_id
               LEFT JOIN users u ON u.id = pp.created_by
              WHERE pp.paid_at BETWEEN ? AND ?{$extra}
              ORDER BY pp.paid_at DESC, pp.id DESC",
            $params
        );
    }
    if ($vista === 'historial') {
        $history = fetch_all(
            "SELECT p.*, s.name AS s_name FROM payables p JOIN suppliers s ON s.id = p.supplier_id
              WHERE p.status IN ('Pagada','Anulada')" . ($fProv ? ' AND p.supplier_id = ?' : '') . "
              ORDER BY p.updated_at DESC LIMIT 300",
            $fProv ? [$fProv] : []
        );
    }
    $ids = array_merge(array_map(fn ($r) => (int) $r['id'], $all), array_map(fn ($r) => (int) $r['id'], $history));
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        foreach (fetch_all("SELECT pp.*, u.name AS u_name FROM payable_payments pp LEFT JOIN users u ON u.id = pp.created_by WHERE pp.payable_id IN ($in) ORDER BY pp.paid_at, pp.id", $ids) as $p) {
            $payments[(int) $p['payable_id']][] = [
                'id' => (int) $p['id'], 'fecha' => date_es($p['paid_at']), 'monto' => (float) $p['amount'],
                'metodo' => (string) ($p['method'] ?? ''), 'ref' => (string) ($p['reference'] ?? ''),
                'nota' => (string) ($p['note'] ?? ''), 'por' => (string) ($p['u_name'] ?? ''),
            ];
        }
    }
}

$bucketLabels = cx_age_buckets();
$planLabels = ['semana' => 'Programado próximos 7 días', 'mes' => 'Programado este mes', 'sin' => 'Sin programar', 'incumplida' => 'Programación pasada'];
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;
$payableForm = function (array $p): array {
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
    return [
        'id' => (int) $p['id'], 'supplier_id' => (string) (int) $p['supplier_id'], 'doc_number' => (string) $p['doc_number'],
        'ncf' => (string) ($p['ncf'] ?? ''), 'concept' => (string) ($p['concept'] ?? ''), 'category' => (string) ($p['category'] ?? ''),
        'issue_date' => (string) $p['issue_date'], 'due_date' => (string) ($p['due_date'] ?? ''), 'scheduled_pay_date' => (string) ($p['scheduled_pay_date'] ?? ''),
        'currency' => cx_currency($p['currency']), 'exchange_rate' => cx_currency($p['currency']) === 'USD' ? $num($p['exchange_rate']) : '',
        'total' => number_format((float) $p['total'], 2, '.', ''), 'itbis_amount' => (float) $p['itbis_amount'] > 0 ? number_format((float) $p['itbis_amount'], 2, '.', '') : '',
        'itbis_retained' => (float) $p['itbis_retained'] > 0 ? number_format((float) $p['itbis_retained'], 2, '.', '') : '',
        'isr_retained' => (float) $p['isr_retained'] > 0 ? number_format((float) $p['isr_retained'], 2, '.', '') : '',
        'notes' => (string) ($p['notes'] ?? ''), 'ret' => ((float) $p['itbis_retained'] + (float) $p['isr_retained']) > 0,
    ];
};
$dueChip = function (array $it): string {
    if ($it['due_date'] === null) {
        return '<span class="cx-muted">—</span>';
    }
    $d = (int) $it['days_to_due'];
    if ($d < 0) {
        return e(date_es($it['due_date'])) . '<br><span class="inv-age-chip inv-age-chip--bad">' . abs($d) . ' d vencida</span>';
    }
    if ($d <= 7) {
        return e(date_es($it['due_date'])) . '<br><span class="inv-age-chip inv-age-chip--warn">' . ($d === 0 ? 'vence hoy' : 'en ' . $d . ' d') . '</span>';
    }
    return e(date_es($it['due_date'])) . '<br><small class="cx-muted">en ' . $d . ' d</small>';
};

$crmTitle = 'Cuentas por pagar';
require_once __DIR__ . '/../includes/crm_header.php';
?>
<?= sch_encabezado('Cuentas por pagar', 'Facturas de proveedores, vencimientos, programación y pagos', 'Al ' . date('d/m/Y')) ?>

<?php if (!$ready): ?>
    <div class="gas-aviso">No hay conexión con la base de datos o falta crear las tablas. Ejecuta <code>php database/migrate.php</code> en el servidor.</div>
<?php endif; ?>

<section class="crm-cockpit">
    <div class="crm-cockpit__top">
        <div class="crm-cockpit__hero crm-cockpit__hero--sales">
            <h2>Lo que se debe a proveedores, y qué toca pagar primero.</h2>
            <p>Registra cada factura de proveedor con su vencimiento; programa la fecha de pago y anota cada pago (también los parciales). El saldo baja solo y el historial queda con quién y cuándo.</p>
            <div class="crm-cockpit__actions">
                <?php if ($ready): ?>
                    <button type="button" class="crm-primary-btn" onclick="window.dispatchEvent(new CustomEvent('cxp-factura',{detail:{}}))" <?= $activeSuppliers ? '' : 'disabled title="Registra primero un proveedor"' ?>><i data-lucide="plus" class="h-4 w-4"></i>Factura de proveedor</button>
                    <button type="button" class="crm-secondary-btn" onclick="window.dispatchEvent(new CustomEvent('cxp-prov',{detail:{}}))"><i data-lucide="truck" class="h-4 w-4"></i>Nuevo proveedor</button>
                <?php endif; ?>
                <button type="button" class="crm-secondary-btn" onclick="crmPdfPreviewOpen('<?= url('crm/cx_resumen_pdf.php?tipo=cxp') ?>','<?= url('crm/cx_resumen_pdf.php?tipo=cxp&download=1') ?>','CxP-gerencial-<?= e(date('Y-m-d')) ?>','Resumen de cuentas por pagar')"><i data-lucide="file-bar-chart" class="h-4 w-4"></i>Resumen (1 página)</button>
                <a href="<?= url('crm/cx_export.php?tipo=cxp') ?>" class="crm-secondary-btn"><i data-lucide="sheet" class="h-4 w-4"></i>Exportar Excel</a>
            </div>
        </div>
        <div class="crm-cockpit__metrics" aria-label="Resumen de cuentas por pagar">
            <article><span>Por pagar</span><strong style="font-size:1.05rem"><?= money($tot['amount']) ?></strong><small><?= e((string) $tot['count']) ?> factura<?= $tot['count'] === 1 ? '' : 's' ?> · <?= e((string) count($supplierBalance)) ?> proveedor<?= count($supplierBalance) === 1 ? '' : 'es' ?></small></article>
            <article><span>Vencido</span><strong style="font-size:1.05rem" class="<?= $tot['overdue'] > 0 ? 'sch-monto--baja' : '' ?>"><?= money($tot['overdue']) ?></strong><small><?= e((string) $tot['overdue_count']) ?> pasaron su vencimiento</small></article>
            <article><span>Vence en 7 días</span><strong style="font-size:1.05rem"><?= money($due7['amount']) ?></strong><small><?= e((string) $due7['n']) ?> factura<?= $due7['n'] === 1 ? '' : 's' ?></small></article>
            <article><span>Pagado este mes</span><strong style="font-size:1.05rem"><?= money($paidMonth) ?></strong><small><?= e(mb_strtolower(cx_month_label(date('Y-m')), 'UTF-8')) ?></small></article>
        </div>
    </div>

    <?php if ($vista === 'pendientes'): ?>
    <article class="crm-card inv-aging">
        <div class="crm-card__head">
            <div>
                <h2><i data-lucide="calendar-clock" class="cfg-ic"></i> Antigüedad de lo pendiente</h2>
                <p>Días desde la fecha de cada factura de proveedor. Antigüedad media ponderada: <b><?= e((string) $tot['weighted_age']) ?> días</b>. Montos en RD$.</p>
            </div>
        </div>
        <div class="inv-aging__grid">
            <?php foreach ($tot['buckets'] as $bk => $b): ?>
                <a class="inv-aging__cell inv-aging__cell--<?= e($b['amount'] > 0.009 ? cx_age_tone($bk) : 'muted') ?> <?= $fTramo === $bk ? 'is-active' : '' ?>" href="<?= $fTramo === $bk ? $link(['tramo' => '']) : $link(['tramo' => $bk]) ?>">
                    <span><?= e($b['label']) ?></span>
                    <strong><?= money($b['amount']) ?></strong>
                    <small><?= e((string) $b['count']) ?> fact. · <?= $tot['amount'] > 0 ? e(number_format($b['amount'] / $tot['amount'] * 100, 1)) : '0.0' ?> %</small>
                </a>
            <?php endforeach; ?>
            <div class="inv-aging__cell inv-aging__cell--total"><span>Total por pagar</span><strong><?= money($tot['amount']) ?></strong><small><?= e((string) $tot['count']) ?> facturas</small></div>
        </div>
    </article>
    <?php endif; ?>

    <article class="crm-data-surface">
        <div class="crm-data-surface__head">
            <div>
                <h3><?= e(['pendientes' => 'Pendiente de pago', 'pagos' => 'Pagos de ' . mb_strtolower(cx_month_label($fMes), 'UTF-8'), 'historial' => 'Facturas pagadas y anuladas', 'proveedores' => 'Proveedores'][$vista]) ?></h3>
                <p><?php if ($vista === 'pendientes'): ?><?= $hasFilters ? e((string) $rowsTot['count']) . ' factura' . ($rowsTot['count'] === 1 ? '' : 's') . ' · ' . money($rowsTot['amount']) : 'Ordenado por vencimiento: lo primero de la lista es lo primero que toca pagar.' ?><?php elseif ($vista === 'proveedores'): ?><?= e((string) count($suppliers)) ?> registrados<?php else: ?>&nbsp;<?php endif; ?></p>
            </div>
            <nav class="cx-tabs" aria-label="Vistas">
                <a href="<?= url('crm/cxp.php') ?>" class="<?= $vista === 'pendientes' ? 'is-active' : '' ?>" <?= $vista === 'pendientes' ? 'aria-current="page"' : '' ?>><i data-lucide="hourglass"></i>Por pagar</a>
                <a href="<?= url('crm/cxp.php?vista=pagos') ?>" class="<?= $vista === 'pagos' ? 'is-active' : '' ?>" <?= $vista === 'pagos' ? 'aria-current="page"' : '' ?>><i data-lucide="banknote"></i>Pagos</a>
                <a href="<?= url('crm/cxp.php?vista=historial') ?>" class="<?= $vista === 'historial' ? 'is-active' : '' ?>" <?= $vista === 'historial' ? 'aria-current="page"' : '' ?>><i data-lucide="archive"></i>Historial</a>
                <a href="<?= url('crm/cxp.php?vista=proveedores') ?>" class="<?= $vista === 'proveedores' ? 'is-active' : '' ?>" <?= $vista === 'proveedores' ? 'aria-current="page"' : '' ?>><i data-lucide="truck"></i>Proveedores</a>
            </nav>
        </div>

        <?php if ($vista === 'pendientes'): ?>
        <form method="get" class="crm-toolbar" style="flex-wrap:wrap;gap:.5rem;padding:0 0 .8rem">
            <div class="crm-search-field" style="flex:1 1 200px"><i data-lucide="search" class="h-4 w-4"></i><input name="q" value="<?= e($fQ) ?>" placeholder="Proveedor, factura, NCF o concepto" class="crm-input" aria-label="Buscar"></div>
            <select name="proveedor" class="crm-select" style="max-width:220px" aria-label="Proveedor"><option value="">Todos los proveedores</option><?php foreach ($suppliers as $s): ?><option value="<?= (int) $s['id'] ?>" <?= $fProv === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select>
            <select name="tramo" class="crm-select" style="max-width:160px" aria-label="Antigüedad"><option value="">Toda antigüedad</option><?php foreach ($bucketLabels as $k => $lbl): ?><option value="<?= e($k) ?>" <?= $fTramo === $k ? 'selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?></select>
            <select name="plan" class="crm-select" style="max-width:210px" aria-label="Programación"><option value="">Cualquier programación</option><?php foreach ($planLabels as $k => $lbl): ?><option value="<?= e($k) ?>" <?= $fPlan === $k ? 'selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?></select>
            <label class="crm-toggle" style="display:inline-flex;align-items:center;gap:.35rem;font-size:.85rem"><input type="checkbox" name="vencidas" value="1" <?= $fVencidas ? 'checked' : '' ?>> Solo vencidas</label>
            <button type="submit" class="crm-secondary-btn"><i data-lucide="filter" class="h-4 w-4"></i>Filtrar</button>
            <?php if ($hasFilters): ?><a href="<?= url('crm/cxp.php') ?>" class="crm-secondary-btn"><i data-lucide="x" class="h-4 w-4"></i>Limpiar</a><?php endif; ?>
        </form>
        <div class="crm-table-wrap">
            <table class="crm-table crm-data-table cx-table">
                <thead><tr><th>Proveedor y concepto</th><th>Factura</th><th>Fecha y antigüedad</th><th>Vence</th><th>Programado</th><th class="text-right">Saldo</th><th class="text-right">Acción</th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r):
                    $raw = $r['raw'];
                    $pay = ['id' => $r['id'], 'doc' => $r['doc'], 'prov' => $r['party_name'], 'saldoTxt' => money_cur($r['balance'], $r['currency']), 'amount' => number_format($r['balance'], 2, '.', ''), 'paid_at' => $today, 'method' => 'Transferencia', 'reference' => '', 'note' => '']; ?>
                    <tr>
                        <td><strong><?= e($r['party_name']) ?></strong><?php if ($r['concept'] !== '' || $r['category'] !== ''): ?><br><span class="cx-muted"><?= e(implode(' · ', array_filter([$r['concept'], $r['category']]))) ?></span><?php endif; ?></td>
                        <td class="ops-nowrap"><strong><?= e($r['doc']) ?></strong><?php if ($r['ncf'] !== '' && $r['ncf'] !== $r['doc']): ?><br><span class="inv-ncf-chip"><?= e($r['ncf']) ?></span><?php endif; ?></td>
                        <td class="ops-nowrap"><?= e(date_es($r['doc_date'])) ?><br><span class="inv-age-chip inv-age-chip--<?= e(cx_age_tone($r['bucket'])) ?>" title="Días desde la fecha de la factura"><?= e((string) $r['age']) ?> días</span></td>
                        <td class="ops-nowrap"><?= $dueChip($r) ?></td>
                        <td class="ops-nowrap"><?= $r['expected'] ? '<span class="inv-age-chip inv-age-chip--' . ($r['expected'] < $today ? 'bad' : 'ok') . '">' . e(date_es($r['expected'])) . '</span>' : '<span class="cx-muted">Sin programar</span>' ?></td>
                        <td class="text-right ops-nowrap">
                            <strong><?= money_cur($r['balance'], $r['currency']) ?></strong>
                            <?php if ($r['currency'] === 'USD'): ?><br><small class="cx-muted"><?= money($r['balance_dop']) ?></small><?php endif; ?>
                            <?php if (abs($r['balance'] - $r['total']) > 0.009): ?><br><small class="cx-muted">de <?= money_cur($r['total'], $r['currency']) ?></small><?php endif; ?>
                        </td>
                        <td class="text-right">
                            <div class="crm-row-actions">
                                <button type="button" class="crm-icon-action" title="Registrar pago" @click='$dispatch("cxp-pago", <?= e(json_encode($pay, JSON_UNESCAPED_UNICODE)) ?>)'><i data-lucide="banknote"></i></button>
                                <button type="button" class="crm-icon-action" title="Programar fecha de pago" @click='$dispatch("cxp-prog", <?= e(json_encode(['id' => $r['id'], 'doc' => $r['doc'], 'prov' => $r['party_name'], 'scheduled_pay_date' => $r['expected'] ?? '', 'note' => ''], JSON_UNESCAPED_UNICODE)) ?>)'><i data-lucide="calendar-check"></i></button>
                                <button type="button" class="crm-icon-action" title="Corregir" @click='$dispatch("cxp-factura", <?= e(json_encode($payableForm($raw), JSON_UNESCAPED_UNICODE)) ?>)'><i data-lucide="pencil"></i></button>
                                <?php if (!empty($payments[$r['id']])): ?><button type="button" class="crm-icon-action" title="Ver pagos (<?= count($payments[$r['id']]) ?>)" @click='$dispatch("cxp-pagos", <?= e(json_encode(['id' => $r['id'], 'doc' => $r['doc'], 'prov' => $r['party_name'], 'cur' => $r['currency']], JSON_UNESCAPED_UNICODE)) ?>)'><i data-lucide="list-checks"></i></button>
                                <?php else: ?><button type="button" class="crm-icon-action crm-icon-action--danger" title="Anular (registrada por error o duplicada)" @click='$dispatch("cxp-anular", <?= e(json_encode(['id' => $r['id'], 'doc' => $r['doc'], 'prov' => $r['party_name']], JSON_UNESCAPED_UNICODE)) ?>)'><i data-lucide="ban"></i></button><?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <?php if ($rows): ?><tfoot><tr class="cx-total"><th colspan="5" scope="row">Total<?= $hasFilters ? ' filtrado' : '' ?></th><td class="text-right"><strong><?= money($rowsTot['amount']) ?></strong></td><td></td></tr></tfoot><?php endif; ?>
            </table>
            <?php if (!$rows): ?>
                <div class="crm-empty"><i data-lucide="wallet" class="h-6 w-6"></i><strong><?= $hasFilters ? 'Sin coincidencias' : ($suppliers ? 'No hay nada pendiente de pago' : 'Empieza por los proveedores') ?></strong><p><?= $hasFilters ? 'Prueba con otros filtros.' : ($suppliers ? 'Registra la próxima factura de proveedor con el botón de arriba.' : 'Registra un proveedor y después sus facturas.') ?></p></div>
            <?php endif; ?>
        </div>

        <?php elseif ($vista === 'pagos'): ?>
        <form method="get" class="crm-toolbar" style="flex-wrap:wrap;gap:.5rem;padding:0 0 .8rem">
            <input type="hidden" name="vista" value="pagos">
            <input type="month" name="mes" value="<?= e($fMes) ?>" class="crm-input" aria-label="Mes" style="max-width:180px">
            <select name="proveedor" class="crm-select" style="max-width:220px" aria-label="Proveedor"><option value="">Todos los proveedores</option><?php foreach ($suppliers as $s): ?><option value="<?= (int) $s['id'] ?>" <?= $fProv === (int) $s['id'] ? 'selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?></select>
            <button type="submit" class="crm-secondary-btn"><i data-lucide="filter" class="h-4 w-4"></i>Ver</button>
        </form>
        <div class="crm-table-wrap">
            <table class="crm-table crm-data-table cx-table">
                <thead><tr><th>Fecha</th><th>Proveedor</th><th>Factura</th><th>Forma y referencia</th><th class="text-right">Monto</th><th>Registró</th><th class="text-right">Acción</th></tr></thead>
                <tbody>
                <?php $sumMes = 0.0; foreach ($payList as $p): $pc = cx_currency($p['currency']); $sumMes += (float) $p['amount'] * cx_rate($pc, $p['exchange_rate']); ?>
                    <tr>
                        <td class="ops-nowrap"><?= e(date_es($p['paid_at'])) ?></td>
                        <td><strong><?= e($p['s_name']) ?></strong><?php if ($p['concept']): ?><br><span class="cx-muted"><?= e($p['concept']) ?></span><?php endif; ?></td>
                        <td><?= e($p['doc_number']) ?><?php if ($p['ncf'] && $p['ncf'] !== $p['doc_number']): ?><br><span class="inv-ncf-chip"><?= e($p['ncf']) ?></span><?php endif; ?></td>
                        <td><?= e($p['method'] ?: '—') ?><?php if ($p['reference']): ?><br><span class="cx-muted"><?= e($p['reference']) ?></span><?php endif; ?><?php if ($p['note']): ?><br><span class="cx-muted"><?= e($p['note']) ?></span><?php endif; ?></td>
                        <td class="text-right ops-nowrap"><strong><?= money_cur($p['amount'], $pc) ?></strong></td>
                        <td><span class="cx-muted"><?= e($p['u_name'] ?? '—') ?></span></td>
                        <td class="text-right">
                            <form method="post" class="cx-abono__anular" style="justify-content:flex-end" onsubmit="return confirm('¿Anular este pago? El monto vuelve al saldo de la factura.');">
                                <?= csrf_field() ?><input type="hidden" name="form" value="pago_anular"><input type="hidden" name="payment_id" value="<?= (int) $p['id'] ?>">
                                <input name="reason" required maxlength="255" class="crm-input" placeholder="Motivo" aria-label="Motivo para anular el pago" style="max-width:140px">
                                <button type="submit" class="crm-icon-action crm-icon-action--danger" title="Anular pago"><i data-lucide="ban"></i></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <?php if ($payList): ?><tfoot><tr class="cx-total"><th colspan="4" scope="row">Total pagado en <?= e(mb_strtolower(cx_month_label($fMes), 'UTF-8')) ?> (RD$)</th><td class="text-right"><strong><?= money($sumMes) ?></strong></td><td colspan="2"></td></tr></tfoot><?php endif; ?>
            </table>
            <?php if (!$payList): ?><div class="crm-empty"><i data-lucide="banknote" class="h-6 w-6"></i><strong>Sin pagos en <?= e(mb_strtolower(cx_month_label($fMes), 'UTF-8')) ?></strong><p>Elige otro mes o registra un pago desde «Por pagar».</p></div><?php endif; ?>
        </div>

        <?php elseif ($vista === 'historial'): ?>
        <div class="crm-table-wrap">
            <table class="crm-table crm-data-table cx-table">
                <thead><tr><th>Proveedor</th><th>Factura</th><th>Fecha</th><th class="text-right">Total</th><th class="text-right">Pagado</th><th>Estado</th><th class="text-right">Acción</th></tr></thead>
                <tbody>
                <?php foreach ($history as $p): $pc = cx_currency($p['currency']); ?>
                    <tr>
                        <td><strong><?= e($p['s_name']) ?></strong><?php if ($p['concept']): ?><br><span class="cx-muted"><?= e($p['concept']) ?></span><?php endif; ?></td>
                        <td><?= e($p['doc_number']) ?><?php if ($p['ncf'] && $p['ncf'] !== $p['doc_number']): ?><br><span class="inv-ncf-chip"><?= e($p['ncf']) ?></span><?php endif; ?></td>
                        <td class="ops-nowrap"><?= e(date_es($p['issue_date'])) ?></td>
                        <td class="text-right ops-nowrap"><?= money_cur($p['total'], $pc) ?></td>
                        <td class="text-right ops-nowrap"><?= money_cur($p['amount_paid'], $pc) ?></td>
                        <td><span class="status-chip <?= $p['status'] === 'Pagada' ? 'gas-estado--ok' : 'gas-estado--cerrado' ?>"><?= e($p['status']) ?></span><?php if ($p['status'] === 'Anulada' && $p['void_reason']): ?><br><span class="cx-muted"><?= e($p['void_reason']) ?></span><?php endif; ?></td>
                        <td class="text-right"><div class="crm-row-actions">
                            <?php if (!empty($payments[(int) $p['id']])): ?><button type="button" class="crm-icon-action" title="Ver pagos" @click='$dispatch("cxp-pagos", <?= e(json_encode(['id' => (int) $p['id'], 'doc' => $p['doc_number'], 'prov' => $p['s_name'], 'cur' => $pc], JSON_UNESCAPED_UNICODE)) ?>)'><i data-lucide="list-checks"></i></button><?php endif; ?>
                            <?php if ($p['status'] === 'Pagada'): ?><button type="button" class="crm-icon-action" title="Corregir datos" @click='$dispatch("cxp-factura", <?= e(json_encode($payableForm($p), JSON_UNESCAPED_UNICODE)) ?>)'><i data-lucide="pencil"></i></button><?php endif; ?>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php if (!$history): ?><div class="crm-empty"><i data-lucide="archive" class="h-6 w-6"></i><strong>Sin historial todavía</strong><p>Las facturas de proveedores pagadas por completo o anuladas quedan aquí.</p></div><?php endif; ?>
        </div>

        <?php else: /* proveedores */ ?>
        <div class="crm-table-wrap">
            <table class="crm-table crm-data-table cx-table">
                <thead><tr><th>Proveedor</th><th>Contacto</th><th class="text-right">Plazo</th><th class="text-right">Facturas</th><th class="text-right">Saldo pendiente</th><th>Estado</th><th class="text-right">Acción</th></tr></thead>
                <tbody>
                <?php foreach ($suppliers as $s): $bal = $supplierBalance[(int) $s['id']] ?? null; ?>
                    <tr>
                        <td><strong><?= e($s['name']) ?></strong><?php if ($s['rnc'] || $s['category']): ?><br><span class="cx-muted"><?= e(implode(' · ', array_filter([$s['rnc'] ? 'RNC ' . $s['rnc'] : '', (string) $s['category']]))) ?></span><?php endif; ?></td>
                        <td><?= e($s['contact_name'] ?: '—') ?><?php if ($s['phone'] || $s['email']): ?><br><span class="cx-muted"><?= e(implode(' · ', array_filter([(string) $s['phone'], (string) $s['email']]))) ?></span><?php endif; ?></td>
                        <td class="text-right"><?= (int) $s['payment_terms_days'] ?> d</td>
                        <td class="text-right"><?= (int) $s['n_docs'] ?></td>
                        <td class="text-right ops-nowrap"><?php if ($bal): ?><a href="<?= url('crm/cxp.php?proveedor=' . (int) $s['id']) ?>"><strong><?= money($bal['amount']) ?></strong></a><br><small class="cx-muted"><?= (int) $bal['count'] ?> pendiente<?= $bal['count'] === 1 ? '' : 's' ?></small><?php else: ?><span class="cx-muted">—</span><?php endif; ?></td>
                        <td><span class="status-chip <?= e(status_class($s['status'])) ?>"><?= e(status_label($s['status'])) ?></span></td>
                        <td class="text-right"><div class="crm-row-actions">
                            <?php if ($s['status'] === 'activo'): ?><button type="button" class="crm-icon-action" title="Registrar factura de este proveedor" @click='$dispatch("cxp-factura", <?= e(json_encode(['supplier_id' => (string) (int) $s['id']], JSON_UNESCAPED_UNICODE)) ?>)'><i data-lucide="file-plus-2"></i></button><?php endif; ?>
                            <button type="button" class="crm-icon-action" title="Editar" @click='$dispatch("cxp-prov", <?= e(json_encode(['id' => (int) $s['id'], 'name' => $s['name'], 'rnc' => (string) $s['rnc'], 'contact_name' => (string) $s['contact_name'], 'email' => (string) $s['email'], 'phone' => (string) $s['phone'], 'address' => (string) $s['address'], 'category' => (string) $s['category'], 'payment_terms_days' => (string) (int) $s['payment_terms_days'], 'status' => $s['status'], 'notes' => (string) $s['notes']], JSON_UNESCAPED_UNICODE)) ?>)'><i data-lucide="pencil"></i></button>
                            <?php if ((int) $s['n_docs'] === 0 && !db_count('payables', 'supplier_id = ?', [(int) $s['id']])): ?>
                                <form method="post" style="display:inline" onsubmit="return confirm('¿Eliminar el proveedor <?= e(addslashes((string) $s['name'])) ?>?');"><?= csrf_field() ?><input type="hidden" name="form" value="proveedor_borrar"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>"><button type="submit" class="crm-icon-action crm-icon-action--danger" title="Eliminar"><i data-lucide="trash-2"></i></button></form>
                            <?php endif; ?>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php if (!$suppliers): ?><div class="crm-empty"><i data-lucide="truck" class="h-6 w-6"></i><strong>Aún no hay proveedores</strong><p>Crea el primero con «Nuevo proveedor».</p></div><?php endif; ?>
        </div>
        <?php endif; ?>
    </article>
</section>

<?php if ($ready): ?>
<!-- Proveedor -->
<div x-data="crmFormModal({id:0,name:'',rnc:'',contact_name:'',email:'',phone:'',address:'',category:'',payment_terms_days:'30',status:'activo',notes:''})" @cxp-prov.window="$event.detail && $event.detail.id ? openEdit($event.detail) : openNew()">
    <dialog x-ref="dlg" class="crm-modal" @click.self="close()" @cancel.prevent="close()" aria-labelledby="cxp-prov-t">
        <form method="post" class="crm-modal__form">
            <?= csrf_field() ?>
            <input type="hidden" name="form" value="proveedor">
            <input type="hidden" name="id" :value="form.id">
            <header class="crm-modal__head">
                <span class="crm-modal__icon"><i data-lucide="truck"></i></span>
                <div class="crm-modal__titles"><h2 id="cxp-prov-t" x-text="form.id ? 'Editar proveedor' : 'Nuevo proveedor'">Nuevo proveedor</h2><p>El plazo de pago calcula solo el vencimiento de sus facturas.</p></div>
                <button type="button" class="crm-modal__close" @click="close()" aria-label="Cerrar"><i data-lucide="x"></i></button>
            </header>
            <div class="crm-modal__body">
                <div class="crm-form-grid">
                    <label class="crm-field"><span class="required">Nombre o razón social</span><input name="name" required maxlength="190" x-model="form.name" class="crm-input"></label>
                    <label class="crm-field"><span>RNC o cédula</span><input name="rnc" maxlength="40" x-model="form.rnc" class="crm-input"></label>
                </div>
                <div class="crm-form-grid">
                    <label class="crm-field"><span>Persona de contacto</span><input name="contact_name" maxlength="160" x-model="form.contact_name" class="crm-input"></label>
                    <label class="crm-field"><span>Teléfono</span><input name="phone" maxlength="80" x-model="form.phone" class="crm-input"></label>
                </div>
                <div class="crm-form-grid">
                    <label class="crm-field"><span>Correo</span><input type="email" name="email" maxlength="190" x-model="form.email" class="crm-input"></label>
                    <label class="crm-field"><span>Categoría</span><input name="category" maxlength="80" x-model="form.category" class="crm-input" list="cxp-cats"></label>
                </div>
                <div class="crm-form-grid">
                    <label class="crm-field"><span class="required">Plazo de pago (días)</span><input type="number" name="payment_terms_days" min="0" max="365" required x-model="form.payment_terms_days" class="crm-input"></label>
                    <label class="crm-field" x-show="form.id" x-cloak><span>Estado</span><select name="status" x-model="form.status" class="crm-select"><option value="activo">Activo</option><option value="inactivo">Inactivo</option></select></label>
                </div>
                <label class="crm-field"><span>Dirección</span><input name="address" maxlength="255" x-model="form.address" class="crm-input"></label>
                <label class="crm-field"><span>Notas</span><textarea name="notes" rows="2" x-model="form.notes" class="crm-input"></textarea></label>
            </div>
            <footer class="crm-modal__foot">
                <button type="button" class="crm-secondary-btn" @click="close()">Cancelar</button>
                <button type="submit" class="crm-primary-btn"><i data-lucide="check" class="h-4 w-4"></i><span x-text="form.id ? 'Guardar cambios' : 'Registrar proveedor'">Registrar proveedor</span></button>
            </footer>
        </form>
    </dialog>
</div>
<datalist id="cxp-cats"><?php foreach (cxp_categories() as $c): ?><option value="<?= e($c) ?>"><?php endforeach; ?></datalist>

<!-- Factura de proveedor -->
<div x-data="cxpFacturaModal()" @cxp-factura.window="abrir($event.detail)">
    <dialog x-ref="dlg" class="crm-modal crm-modal--wide" @click.self="close()" @cancel.prevent="close()" aria-labelledby="cxp-fac-t">
        <form method="post" class="crm-modal__form">
            <?= csrf_field() ?>
            <input type="hidden" name="form" value="factura">
            <input type="hidden" name="id" :value="form.id">
            <header class="crm-modal__head">
                <span class="crm-modal__icon"><i data-lucide="file-plus-2"></i></span>
                <div class="crm-modal__titles"><h2 id="cxp-fac-t" x-text="form.id ? 'Corregir factura de proveedor' : 'Factura de proveedor'">Factura de proveedor</h2><p>Si dejas el vencimiento vacío se calcula con el plazo del proveedor.</p></div>
                <button type="button" class="crm-modal__close" @click="close()" aria-label="Cerrar"><i data-lucide="x"></i></button>
            </header>
            <div class="crm-modal__body">
                <div class="crm-form-grid">
                    <label class="crm-field"><span class="required">Proveedor</span>
                        <select name="supplier_id" required x-model="form.supplier_id" class="crm-select">
                            <option value="">Seleccionar</option>
                            <?php foreach ($suppliers as $s): ?><option value="<?= (int) $s['id'] ?>" <?= $s['status'] !== 'activo' ? 'disabled' : '' ?>><?= e($s['name']) ?><?= $s['status'] !== 'activo' ? ' (inactivo)' : '' ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label class="crm-field"><span>Concepto</span><input name="concept" maxlength="190" x-model="form.concept" class="crm-input" placeholder="Qué se compró o qué servicio fue"></label>
                </div>
                <div class="crm-form-grid" style="grid-template-columns:repeat(3,minmax(0,1fr))">
                    <label class="crm-field"><span class="required">No. de factura</span><input name="doc_number" maxlength="60" x-model="form.doc_number" class="crm-input" :required="!form.ncf"></label>
                    <label class="crm-field"><span>NCF</span><input name="ncf" maxlength="19" x-model="form.ncf" class="crm-input" placeholder="B0100000001"></label>
                    <label class="crm-field"><span>Categoría</span><input name="category" maxlength="80" x-model="form.category" class="crm-input" list="cxp-cats"></label>
                </div>
                <div class="crm-form-grid" style="grid-template-columns:repeat(3,minmax(0,1fr))">
                    <label class="crm-field"><span class="required">Fecha de la factura</span><input type="date" name="issue_date" required x-model="form.issue_date" class="crm-input"></label>
                    <label class="crm-field"><span>Vence</span><input type="date" name="due_date" x-model="form.due_date" class="crm-input" :placeholder="vencePorPlazo()"><small class="cx-ayuda" x-show="!form.due_date && vencePorPlazo()" x-text="'Por plazo: ' + vencePorPlazo()"></small></label>
                    <label class="crm-field"><span>Pago programado</span><input type="date" name="scheduled_pay_date" x-model="form.scheduled_pay_date" class="crm-input"></label>
                </div>
                <div class="crm-form-grid" style="grid-template-columns:repeat(3,minmax(0,1fr))">
                    <label class="crm-field"><span>Moneda</span><select name="currency" x-model="form.currency" class="crm-select"><option value="DOP">RD$ pesos</option><option value="USD">US$ dólares</option></select></label>
                    <label class="crm-field" x-show="form.currency === 'USD'" x-cloak><span class="required">Tasa (RD$ por US$)</span><input name="exchange_rate" x-model="form.exchange_rate" inputmode="decimal" class="crm-input"></label>
                    <label class="crm-field"><span class="required">Total de la factura</span><input name="total" required x-model="form.total" inputmode="decimal" class="crm-input text-right" placeholder="0.00"></label>
                    <label class="crm-field"><span>ITBIS facturado</span><input name="itbis_amount" x-model="form.itbis_amount" inputmode="decimal" class="crm-input text-right" placeholder="Incluido en el total"></label>
                </div>
                <details class="cx-details" :open="form.ret">
                    <summary>Retenciones que la empresa le practica (opcional)</summary>
                    <div class="crm-form-grid">
                        <label class="crm-field"><span>ITBIS retenido</span><input name="itbis_retained" x-model="form.itbis_retained" inputmode="decimal" class="crm-input text-right"></label>
                        <label class="crm-field"><span>ISR retenido</span><input name="isr_retained" x-model="form.isr_retained" inputmode="decimal" class="crm-input text-right"></label>
                    </div>
                    <p class="cx-ayuda">Lo retenido no se le paga al proveedor: el saldo pendiente es el total menos las retenciones.</p>
                </details>
                <label class="crm-field"><span>Notas</span><textarea name="notes" rows="2" x-model="form.notes" class="crm-input"></textarea></label>
            </div>
            <footer class="crm-modal__foot">
                <button type="button" class="crm-secondary-btn" @click="close()">Cancelar</button>
                <button type="submit" class="crm-primary-btn"><i data-lucide="check" class="h-4 w-4"></i><span x-text="form.id ? 'Guardar cambios' : 'Registrar factura'">Registrar factura</span></button>
            </footer>
        </form>
    </dialog>
</div>

<!-- Pago -->
<div x-data="crmFormModal({id:0,doc:'',prov:'',saldoTxt:'',amount:'',paid_at:'<?= e($today) ?>',method:'Transferencia',reference:'',note:''})" @cxp-pago.window="openEdit($event.detail)">
    <dialog x-ref="dlg" class="crm-modal" @click.self="close()" @cancel.prevent="close()" aria-labelledby="cxp-pago-t">
        <form method="post" class="crm-modal__form">
            <?= csrf_field() ?>
            <input type="hidden" name="form" value="pago">
            <input type="hidden" name="id" :value="form.id">
            <header class="crm-modal__head">
                <span class="crm-modal__icon"><i data-lucide="banknote"></i></span>
                <div class="crm-modal__titles"><h2 id="cxp-pago-t">Registrar pago</h2><p><span x-text="form.prov"></span> · factura <span x-text="form.doc"></span> · saldo <b x-text="form.saldoTxt"></b></p></div>
                <button type="button" class="crm-modal__close" @click="close()" aria-label="Cerrar"><i data-lucide="x"></i></button>
            </header>
            <div class="crm-modal__body">
                <div class="crm-form-grid">
                    <label class="crm-field"><span class="required">Monto pagado</span><input name="amount" required x-model="form.amount" inputmode="decimal" class="crm-input text-right"></label>
                    <label class="crm-field"><span class="required">Fecha</span><input type="date" name="paid_at" required max="<?= e($today) ?>" x-model="form.paid_at" class="crm-input"></label>
                </div>
                <div class="crm-form-grid">
                    <label class="crm-field"><span>Forma de pago</span><select name="method" x-model="form.method" class="crm-select"><?php foreach (cxp_payment_methods() as $pm): ?><option><?= e($pm) ?></option><?php endforeach; ?></select></label>
                    <label class="crm-field"><span>Referencia</span><input name="reference" maxlength="120" x-model="form.reference" class="crm-input" placeholder="No. de transferencia o cheque"></label>
                </div>
                <label class="crm-field"><span>Nota</span><input name="note" maxlength="255" x-model="form.note" class="crm-input"></label>
                <p class="cx-ayuda">Puede ser un pago parcial. Cuando el saldo llega a cero, la factura pasa a «Pagada».</p>
            </div>
            <footer class="crm-modal__foot">
                <button type="button" class="crm-secondary-btn" @click="close()">Cancelar</button>
                <button type="submit" class="crm-primary-btn"><i data-lucide="check" class="h-4 w-4"></i>Registrar pago</button>
            </footer>
        </form>
    </dialog>
</div>

<!-- Programar pago -->
<div x-data="crmFormModal({id:0,doc:'',prov:'',scheduled_pay_date:'',note:''})" @cxp-prog.window="openEdit($event.detail)">
    <dialog x-ref="dlg" class="crm-modal" @click.self="close()" @cancel.prevent="close()" aria-labelledby="cxp-prog-t">
        <form method="post" class="crm-modal__form">
            <?= csrf_field() ?>
            <input type="hidden" name="form" value="programar">
            <input type="hidden" name="id" :value="form.id">
            <header class="crm-modal__head">
                <span class="crm-modal__icon"><i data-lucide="calendar-check"></i></span>
                <div class="crm-modal__titles"><h2 id="cxp-prog-t">Programar pago</h2><p><span x-text="form.prov"></span> · factura <span x-text="form.doc"></span></p></div>
                <button type="button" class="crm-modal__close" @click="close()" aria-label="Cerrar"><i data-lucide="x"></i></button>
            </header>
            <div class="crm-modal__body">
                <label class="crm-field"><span>Fecha en que se piensa pagar</span><input type="date" name="scheduled_pay_date" x-model="form.scheduled_pay_date" class="crm-input"></label>
                <label class="crm-field"><span>Nota (queda en el historial)</span><input name="note" maxlength="200" x-model="form.note" class="crm-input"></label>
                <p class="cx-ayuda">Déjala vacía para quitar la programación.</p>
            </div>
            <footer class="crm-modal__foot">
                <button type="button" class="crm-secondary-btn" @click="close()">Cancelar</button>
                <button type="submit" class="crm-primary-btn"><i data-lucide="check" class="h-4 w-4"></i>Guardar</button>
            </footer>
        </form>
    </dialog>
</div>

<!-- Anular factura de proveedor -->
<div x-data="crmFormModal({id:0,doc:'',prov:''})" @cxp-anular.window="openEdit($event.detail)">
    <dialog x-ref="dlg" class="crm-modal" @click.self="close()" @cancel.prevent="close()" aria-labelledby="cxp-anular-t">
        <form method="post" class="crm-modal__form">
            <?= csrf_field() ?>
            <input type="hidden" name="form" value="anular">
            <input type="hidden" name="id" :value="form.id">
            <header class="crm-modal__head">
                <span class="crm-modal__icon"><i data-lucide="ban"></i></span>
                <div class="crm-modal__titles"><h2 id="cxp-anular-t">Anular factura de proveedor</h2><p><span x-text="form.prov"></span> · factura <span x-text="form.doc"></span></p></div>
                <button type="button" class="crm-modal__close" @click="close()" aria-label="Cerrar"><i data-lucide="x"></i></button>
            </header>
            <div class="crm-modal__body">
                <label class="crm-field"><span class="required">Motivo</span><input name="reason" required maxlength="255" class="crm-input" placeholder="Ej. Registrada dos veces"></label>
                <p class="cx-ayuda">La factura deja de sumar en lo pendiente y queda en el historial como anulada.</p>
            </div>
            <footer class="crm-modal__foot">
                <button type="button" class="crm-secondary-btn" @click="close()">Cancelar</button>
                <button type="submit" class="crm-danger-btn"><i data-lucide="ban" class="h-4 w-4"></i>Anular</button>
            </footer>
        </form>
    </dialog>
</div>

<!-- Pagos de una factura -->
<div x-data="cxpPagosModal()" @cxp-pagos.window="openEdit($event.detail)">
    <dialog x-ref="dlg" class="crm-modal" @click.self="close()" @cancel.prevent="close()" aria-labelledby="cxp-pagos-t">
        <div class="crm-modal__form">
            <header class="crm-modal__head">
                <span class="crm-modal__icon"><i data-lucide="list-checks"></i></span>
                <div class="crm-modal__titles"><h2 id="cxp-pagos-t">Pagos registrados</h2><p><span x-text="form.prov"></span> · factura <span x-text="form.doc"></span></p></div>
                <button type="button" class="crm-modal__close" @click="close()" aria-label="Cerrar"><i data-lucide="x"></i></button>
            </header>
            <div class="crm-modal__body">
                <template x-for="p in lista()" :key="p.id">
                    <div class="cx-abono">
                        <div><b x-text="fmt(p.monto, form.cur)"></b> · <span x-text="p.fecha"></span><span x-show="p.metodo" x-text="' · ' + p.metodo"></span><span x-show="p.ref" x-text="' · ' + p.ref"></span><br><small class="cx-muted" x-text="(p.nota ? p.nota + ' · ' : '') + (p.por ? 'registró ' + p.por : '')"></small></div>
                        <form method="post" class="cx-abono__anular" onsubmit="return confirm('¿Anular este pago? El monto vuelve al saldo de la factura.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="form" value="pago_anular">
                            <input type="hidden" name="payment_id" :value="p.id">
                            <input name="reason" required maxlength="255" class="crm-input" placeholder="Motivo para anular" aria-label="Motivo para anular el pago">
                            <button type="submit" class="crm-icon-action crm-icon-action--danger" title="Anular pago"><i data-lucide="ban"></i></button>
                        </form>
                    </div>
                </template>
            </div>
            <footer class="crm-modal__foot"><button type="button" class="crm-secondary-btn" @click="close()">Cerrar</button></footer>
        </div>
    </dialog>
</div>

<script>
window.CXP = {
    terms: <?= json_encode((object) $supplierTerms, $jsonFlags) ?>,
    payments: <?= json_encode((object) $payments, $jsonFlags) ?>,
    today: <?= json_encode($today) ?>
};
window.cxpFacturaModal = function () {
    var base = { id: 0, supplier_id: '', doc_number: '', ncf: '', concept: '', category: '', issue_date: window.CXP.today, due_date: '', scheduled_pay_date: '', currency: 'DOP', exchange_rate: '', total: '', itbis_amount: '', itbis_retained: '', isr_retained: '', notes: '', ret: false };
    var m = window.crmFormModal(base);
    m.abrir = function (d) { if (d && d.id) { this.openEdit(d); } else { this.openNew(); if (d && d.supplier_id) { this.form.supplier_id = String(d.supplier_id); } } };
    m.vencePorPlazo = function () {
        var t = window.CXP.terms[this.form.supplier_id];
        if (t === undefined || !this.form.issue_date) { return ''; }
        var d = new Date(this.form.issue_date + 'T12:00:00'); d.setDate(d.getDate() + Number(t));
        return d.toLocaleDateString('es-DO', { day: '2-digit', month: '2-digit', year: 'numeric' }) + ' (' + t + ' d)';
    };
    return m;
};
window.cxpPagosModal = function () {
    var m = window.crmFormModal({ id: 0, doc: '', prov: '', cur: 'DOP' });
    m.lista = function () { return (window.CXP.payments[this.form.id] || []); };
    m.fmt = function (v, cur) { return (cur === 'USD' ? 'US$ ' : 'RD$ ') + Number(v || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
    return m;
};
</script>
<?php endif; ?>
<?php require_once __DIR__ . '/../includes/crm_footer.php'; ?>
