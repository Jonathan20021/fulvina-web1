<?php
/**
 * Cuentas por cobrar.
 *
 * Sustituye el Excel con el que Cobros llevaba lo pendiente («OCTUBRE 2026 ·
 * cliente · monto · fecha estimada»): las facturas emitidas con saldo salen
 * solas de la facturación, y lo que aún no tiene factura (avances de
 * licitación, el resto de una cotización aprobada…) se registra aquí con sus
 * abonos. A cada documento se le pone la fecha estimada de cobro y una nota.
 *
 *   ?vista=detalle   lista agrupada por mes de origen (por defecto)
 *   ?vista=clientes  resumen por cliente y antigüedad (lo mismo que el PDF gerencial)
 *   ?vista=cerradas  cuentas sin factura ya cobradas, facturadas o anuladas
 *   Filtros: cliente, tramo, origen (factura|otra), plan (mes|semana|sin|incumplida), vencidas, q
 *
 * Permiso: la lista nominal de cartera (contabilidad). Para modificar hace
 * falta además facturas.edit, igual que para registrar un cobro.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_cartera();
verify_csrf();

$hasDb = db(false) && table_exists('invoices');
if ($hasDb) {
    ensure_invoice_schema();
    ensure_cxc_schema();
}
$ready = $hasDb && cxc_available();
$canEdit = current_can('facturas.edit');

/* ---- Filtros (lista blanca) ---------------------------------------------- */
$vista = in_array($_GET['vista'] ?? '', ['detalle', 'clientes', 'cerradas'], true) ? (string) $_GET['vista'] : 'detalle';
$fCliente = max(0, (int) ($_GET['cliente'] ?? 0));
$fTramo = array_key_exists((string) ($_GET['tramo'] ?? ''), cx_age_buckets()) ? (string) $_GET['tramo'] : '';
$fOrigen = in_array($_GET['origen'] ?? '', ['factura', 'otra'], true) ? (string) $_GET['origen'] : '';
$fPlan = in_array($_GET['plan'] ?? '', ['mes', 'semana', 'sin', 'incumplida'], true) ? (string) $_GET['plan'] : '';
$fVencidas = !empty($_GET['vencidas']);
$fQ = cx_text($_GET['q'] ?? '', 80);
$query = array_filter(['vista' => $vista === 'detalle' ? '' : $vista, 'cliente' => $fCliente ?: '', 'tramo' => $fTramo, 'origen' => $fOrigen, 'plan' => $fPlan, 'vencidas' => $fVencidas ? '1' : '', 'q' => $fQ], fn ($v) => $v !== '');
$here = 'crm/cxc.php' . ($query ? '?' . http_build_query($query) : '');
$link = fn (array $over) => url('crm/cxc.php' . (($q = array_filter(array_merge($query, $over), fn ($v) => $v !== '' && $v !== null)) ? '?' . http_build_query($q) : ''));

/* ---- Acciones ------------------------------------------------------------ */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $ready) {
    if (!$canEdit) {
        flash('warning', 'Tu rol puede ver la cobranza, pero no modificarla.');
        redirect($here);
    }
    $id = (int) ($_POST['id'] ?? 0);
    [$ok, $msg] = match ((string) ($_POST['form'] ?? '')) {
        'seguimiento' => cxc_save_followup((string) ($_POST['source'] ?? ''), $id, valid_date((string) ($_POST['expected'] ?? '')), (string) ($_POST['note'] ?? '')),
        'otra' => array_slice(other_receivable_save($_POST, $id), 0, 2),
        'abono' => other_receivable_pay($id, $_POST),
        'abono_anular' => other_receivable_payment_void((int) ($_POST['payment_id'] ?? 0), (string) ($_POST['reason'] ?? '')),
        'cerrar' => other_receivable_close($id, (string) ($_POST['as'] ?? ''), (string) ($_POST['reason'] ?? ''), (int) ($_POST['invoice_id'] ?? 0)),
        'reabrir' => other_receivable_reopen($id),
        'saldo' => cxc_invoice_adjust($id, $_POST),
        default => [false, 'Acción no reconocida.'],
    };
    flash($ok ? 'success' : 'error', $msg);
    redirect($here);
}

/* ---- Datos --------------------------------------------------------------- */
$all = $ready ? cxc_items() : [];
$tot = cx_totals($all);
$filters = ['party' => $fCliente, 'bucket' => $fTramo, 'source' => $fOrigen, 'plan' => $fPlan, 'overdue' => $fVencidas, 'q' => $fQ];
$rows = cx_filter($all, $filters);
$rowsTot = cx_totals($rows);
$hasFilters = $fCliente || $fTramo !== '' || $fOrigen !== '' || $fPlan !== '' || $fVencidas || $fQ !== '';

$months = [];
foreach ($rows as $r) {
    $ym = substr($r['doc_date'], 0, 7);
    $months[$ym] ??= ['label' => cx_month_label($ym), 'rows' => [], 'amount' => 0.0];
    $months[$ym]['rows'][] = $r;
    $months[$ym]['amount'] += $r['balance_dop'];
}
ksort($months);
$byClient = cx_by_party($rows);

$partyOptions = [];
foreach ($all as $r) {
    $partyOptions[$r['party_id']] = $r['party_name'];
}
asort($partyOptions, SORT_NATURAL | SORT_FLAG_CASE);

$clients = $ready ? fetch_all("SELECT id, name, rnc FROM clients ORDER BY name") : [];
$quotes = $ready ? cxc_quote_options() : [];

/* Abonos de las cuentas sin factura (para verlos y anularlos) y facturas
   candidatas para «ya se facturó», solo de los clientes que las necesitan. */
$otherIds = array_map(fn ($r) => (int) $r['id'], array_filter($all, fn ($r) => $r['source'] === 'otra'));
$payments = [];
$invoiceChoices = [];
if ($ready) {
    $closed = $vista === 'cerradas'
        ? fetch_all("SELECT o.*, c.name AS c_name, i.invoice_number, q.quote_number,
                            u.name AS u_name
                       FROM other_receivables o
                       LEFT JOIN clients c ON c.id = o.client_id
                       LEFT JOIN invoices i ON i.id = o.invoice_id
                       LEFT JOIN quotes q ON q.id = o.quote_id
                       LEFT JOIN users u ON u.id = o.created_by
                      WHERE o.status <> 'Pendiente'
                      ORDER BY COALESCE(o.closed_at, o.updated_at) DESC LIMIT 200")
        : [];
    $payIds = array_merge($otherIds, array_map(fn ($r) => (int) $r['id'], array_filter($closed, fn ($r) => $r['status'] === 'Cobrada')));
    if ($payIds) {
        $in = implode(',', array_fill(0, count($payIds), '?'));
        foreach (fetch_all("SELECT p.*, u.name AS u_name FROM other_receivable_payments p LEFT JOIN users u ON u.id = p.created_by WHERE p.receivable_id IN ($in) ORDER BY p.paid_at, p.id", $payIds) as $p) {
            $payments[(int) $p['receivable_id']][] = [
                'id' => (int) $p['id'], 'fecha' => date_es($p['paid_at']), 'monto' => (float) $p['amount'],
                'metodo' => (string) ($p['method'] ?? ''), 'ref' => (string) ($p['reference'] ?? ''),
                'nota' => (string) ($p['note'] ?? ''), 'por' => (string) ($p['u_name'] ?? ''),
            ];
        }
    }
    $clientIdsOther = array_values(array_unique(array_map(fn ($r) => (int) $r['party_id'], array_filter($all, fn ($r) => $r['source'] === 'otra'))));
    if ($clientIdsOther) {
        $in = implode(',', array_fill(0, count($clientIdsOther), '?'));
        foreach (fetch_all("SELECT id, client_id, invoice_number, ncf, total, currency, issue_date FROM invoices WHERE client_id IN ($in) AND status IN ('Emitida','Pagada') ORDER BY issue_date DESC, id DESC", $clientIdsOther) as $i) {
            $invoiceChoices[(int) $i['client_id']][] = ['id' => (int) $i['id'], 'label' => $i['invoice_number'] . ($i['ncf'] ? ' · ' . $i['ncf'] : '') . ' · ' . date_es($i['issue_date']) . ' · ' . money_cur($i['total'], (string) $i['currency'])];
        }
    }
} else {
    $closed = [];
}

$bucketLabels = cx_age_buckets();
$planLabels = ['mes' => 'Esperado este mes', 'semana' => 'Próximos 7 días', 'sin' => 'Sin fecha estimada', 'incumplida' => 'Fecha estimada pasada'];
$today = date('Y-m-d');
$jsonFlags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;

/** Fecha estimada con su estado: pasada (rojo), esta semana (bronce), futura. */
$planChip = function (?string $d) use ($today): string {
    if ($d === null) {
        return '<span class="cx-muted">Sin fecha</span>';
    }
    $dias = cx_days($today, $d);
    if ($dias < 0) {
        return '<span class="inv-age-chip inv-age-chip--bad" title="La fecha estimada ya pasó y sigue pendiente">' . e(date_es($d)) . '</span><br><small class="cx-muted">hace ' . abs($dias) . ' d</small>';
    }
    if ($dias <= 7) {
        return '<span class="inv-age-chip inv-age-chip--warn">' . e(date_es($d)) . '</span><br><small class="cx-muted">' . ($dias === 0 ? 'hoy' : 'en ' . $dias . ' d') . '</small>';
    }
    return '<span class="inv-age-chip inv-age-chip--ok">' . e(date_es($d)) . '</span>';
};

$crmTitle = 'Cuentas por cobrar';
require_once __DIR__ . '/../includes/crm_header.php';
?>
<?= sch_encabezado('Cuentas por cobrar', 'Facturas con saldo y cuentas aún sin factura, con su fecha estimada de cobro', 'Al ' . date('d/m/Y')) ?>

<?php if (!$ready): ?>
    <div class="gas-aviso">No hay conexión con la base de datos o falta crear las tablas. Ejecuta <code>php database/migrate.php</code> en el servidor.</div>
<?php endif; ?>

<section class="crm-cockpit">
    <div class="crm-cockpit__top">
        <div class="crm-cockpit__hero crm-cockpit__hero--sales">
            <h2>Todo lo que los clientes deben, y cuándo se espera cobrarlo.</h2>
            <p>Las facturas emitidas con saldo entran solas. Lo que todavía no se ha facturado —un avance de licitación, el resto de una cotización aprobada— se registra aquí para que el total sea el real. La antigüedad se cuenta desde la fecha del documento.</p>
            <div class="crm-cockpit__actions">
                <button type="button" class="crm-primary-btn" onclick="crmPdfPreviewOpen('<?= url('crm/cx_resumen_pdf.php?tipo=cxc') ?>','<?= url('crm/cx_resumen_pdf.php?tipo=cxc&download=1') ?>','CxC-gerencial-<?= e(date('Y-m-d')) ?>','Reporte gerencial')"><i data-lucide="file-bar-chart" class="h-4 w-4"></i>Reporte gerencial (1 página)</button>
                <?php if ($canEdit && $ready): ?>
                    <button type="button" class="crm-secondary-btn" onclick="window.dispatchEvent(new CustomEvent('cx-otra',{detail:{}}))"><i data-lucide="plus" class="h-4 w-4"></i>Cuenta sin factura</button>
                    <a href="<?= url('crm/cobro.php') ?>" class="crm-secondary-btn"><i data-lucide="hand-coins" class="h-4 w-4"></i>Registrar cobro de factura</a>
                <?php endif; ?>
                <a href="<?= url('crm/cx_export.php?tipo=cxc') ?>" class="crm-secondary-btn"><i data-lucide="sheet" class="h-4 w-4"></i>Exportar Excel</a>
            </div>
        </div>
        <div class="crm-cockpit__metrics" aria-label="Resumen de cuentas por cobrar">
            <article><span>Por cobrar</span><strong style="font-size:1.05rem"><?= money($tot['amount']) ?></strong><small><?= e((string) $tot['count']) ?> documento<?= $tot['count'] === 1 ? '' : 's' ?> · <?php $nClientes = count(cx_by_party($all)); ?><?= e((string) $nClientes) ?> cliente<?= $nClientes === 1 ? '' : 's' ?></small></article>
            <article><span>Vencido</span><strong style="font-size:1.05rem" class="<?= $tot['overdue'] > 0 ? 'sch-monto--baja' : '' ?>"><?= money($tot['overdue']) ?></strong><small><?= e((string) $tot['overdue_count']) ?> pasaron su vencimiento</small></article>
            <article><span>Esperado este mes</span><strong style="font-size:1.05rem"><?= money($tot['month']) ?></strong><small><?= e((string) $tot['month_count']) ?> con fecha estimada en <?= e(mb_strtolower(cx_month_label(date('Y-m')), 'UTF-8')) ?></small></article>
            <article><span>Sin fecha estimada</span><strong style="font-size:1.05rem"><?= money($tot['nodate']) ?></strong><small><?= e((string) $tot['nodate_count']) ?> documento<?= $tot['nodate_count'] === 1 ? '' : 's' ?><?= $tot['broken_count'] ? ' · ' . e((string) $tot['broken_count']) . ' con fecha pasada' : '' ?></small></article>
        </div>
    </div>

    <article class="crm-card inv-aging">
        <div class="crm-card__head">
            <div>
                <h2><i data-lucide="calendar-clock" class="cfg-ic"></i> Antigüedad de lo pendiente</h2>
                <p>Días desde la fecha de cada documento hasta hoy. Antigüedad media ponderada por monto: <b><?= e((string) $tot['weighted_age']) ?> días</b>. Montos en RD$ (lo facturado en USD, a la tasa del documento). Pulsa un tramo para filtrar.</p>
            </div>
        </div>
        <div class="inv-aging__grid">
            <?php foreach ($tot['buckets'] as $bk => $b): ?>
                <a class="inv-aging__cell inv-aging__cell--<?= e($b['amount'] > 0.009 ? cx_age_tone($bk) : 'muted') ?> <?= $fTramo === $bk ? 'is-active' : '' ?>" href="<?= $fTramo === $bk ? $link(['tramo' => '']) : $link(['tramo' => $bk]) ?>">
                    <span><?= e($b['label']) ?></span>
                    <strong><?= money($b['amount']) ?></strong>
                    <small><?= e((string) $b['count']) ?> doc. · <?= $tot['amount'] > 0 ? e(number_format($b['amount'] / $tot['amount'] * 100, 1)) : '0.0' ?> %</small>
                </a>
            <?php endforeach; ?>
            <div class="inv-aging__cell inv-aging__cell--total">
                <span>Total por cobrar</span>
                <strong><?= money($tot['amount']) ?></strong>
                <small><?= e((string) $tot['count']) ?> documentos</small>
            </div>
        </div>
    </article>

    <article class="crm-data-surface">
        <div class="crm-data-surface__head">
            <div>
                <h3><?= $vista === 'clientes' ? 'Resumen por cliente' : ($vista === 'cerradas' ? 'Cuentas sin factura cerradas' : 'Pendiente por mes de origen') ?></h3>
                <p><?php if ($vista === 'cerradas'): ?>Cobradas, facturadas en el CRM o anuladas. Desde aquí se reabren.<?php elseif ($hasFilters): ?><?= e((string) $rowsTot['count']) ?> documento<?= $rowsTot['count'] === 1 ? '' : 's' ?> · <?= money($rowsTot['amount']) ?><?php elseif ($vista === 'clientes'): ?>Lo mismo que el reporte gerencial: el saldo de cada cliente repartido por antigüedad.<?php else: ?>Como el cuadro de Cobros: cada mes con sus documentos, el saldo y la fecha estimada.<?php endif; ?></p>
            </div>
            <nav class="cx-tabs" aria-label="Vistas">
                <a href="<?= $link(['vista' => '']) ?>" class="<?= $vista === 'detalle' ? 'is-active' : '' ?>" <?= $vista === 'detalle' ? 'aria-current="page"' : '' ?>><i data-lucide="calendar-range"></i>Por mes</a>
                <a href="<?= $link(['vista' => 'clientes']) ?>" class="<?= $vista === 'clientes' ? 'is-active' : '' ?>" <?= $vista === 'clientes' ? 'aria-current="page"' : '' ?>><i data-lucide="building-2"></i>Por cliente</a>
                <a href="<?= $link(['vista' => 'cerradas']) ?>" class="<?= $vista === 'cerradas' ? 'is-active' : '' ?>" <?= $vista === 'cerradas' ? 'aria-current="page"' : '' ?>><i data-lucide="archive"></i>Cerradas</a>
            </nav>
        </div>

        <?php if ($vista !== 'cerradas'): ?>
        <form method="get" class="crm-toolbar" style="flex-wrap:wrap;gap:.5rem;padding:0 0 .8rem">
            <?php if ($vista !== 'detalle'): ?><input type="hidden" name="vista" value="<?= e($vista) ?>"><?php endif; ?>
            <div class="crm-search-field" style="flex:1 1 200px"><i data-lucide="search" class="h-4 w-4"></i><input name="q" value="<?= e($fQ) ?>" placeholder="Cliente, factura, NCF, concepto o nota" class="crm-input" aria-label="Buscar"></div>
            <select name="cliente" class="crm-select" style="max-width:220px" aria-label="Cliente"><option value="">Todos los clientes</option><?php foreach ($partyOptions as $pid => $pname): ?><option value="<?= (int) $pid ?>" <?= $fCliente === (int) $pid ? 'selected' : '' ?>><?= e($pname) ?></option><?php endforeach; ?></select>
            <select name="tramo" class="crm-select" style="max-width:160px" aria-label="Antigüedad"><option value="">Toda antigüedad</option><?php foreach ($bucketLabels as $k => $lbl): ?><option value="<?= e($k) ?>" <?= $fTramo === $k ? 'selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?></select>
            <select name="plan" class="crm-select" style="max-width:190px" aria-label="Fecha estimada"><option value="">Cualquier fecha estimada</option><?php foreach ($planLabels as $k => $lbl): ?><option value="<?= e($k) ?>" <?= $fPlan === $k ? 'selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?></select>
            <select name="origen" class="crm-select" style="max-width:150px" aria-label="Origen"><option value="">Facturas y otras</option><option value="factura" <?= $fOrigen === 'factura' ? 'selected' : '' ?>>Solo facturas</option><option value="otra" <?= $fOrigen === 'otra' ? 'selected' : '' ?>>Solo sin factura</option></select>
            <label class="crm-toggle" style="display:inline-flex;align-items:center;gap:.35rem;font-size:.85rem"><input type="checkbox" name="vencidas" value="1" <?= $fVencidas ? 'checked' : '' ?>> Solo vencidas</label>
            <button type="submit" class="crm-secondary-btn"><i data-lucide="filter" class="h-4 w-4"></i>Filtrar</button>
            <?php if ($hasFilters): ?><a href="<?= url('crm/cxc.php' . ($vista !== 'detalle' ? '?vista=' . $vista : '')) ?>" class="crm-secondary-btn"><i data-lucide="x" class="h-4 w-4"></i>Limpiar</a><?php endif; ?>
        </form>
        <?php endif; ?>

        <?php if ($vista === 'detalle'): ?>
        <div class="crm-table-wrap">
            <table class="crm-table crm-data-table cx-table">
                <thead><tr><th>Cliente y concepto</th><th>Documento</th><th>Fecha y antigüedad</th><th>Vence</th><th class="text-right">Saldo</th><th>Fecha estimada</th><th class="text-right">Acción</th></tr></thead>
                <?php foreach ($months as $ym => $m): ?>
                    <tbody>
                    <tr class="cx-month"><th colspan="4" scope="rowgroup"><?= e($m['label']) ?> <small><?= e((string) count($m['rows'])) ?> documento<?= count($m['rows']) === 1 ? '' : 's' ?></small></th><td class="text-right"><strong><?= money($m['amount']) ?></strong></td><td colspan="2"></td></tr>
                    <?php foreach ($m['rows'] as $r):
                        $isOther = $r['source'] === 'otra';
                        $seg = ['source' => $r['source'], 'id' => $r['id'], 'doc' => $r['doc'], 'cliente' => $r['party_name'], 'saldo' => money_cur($r['balance'], $r['currency']), 'expected' => $r['expected'] ?? '', 'note' => $r['note']];
                    ?>
                        <tr>
                            <td>
                                <strong><?= e($r['party_name']) ?></strong>
                                <?php if ($r['concept'] !== ''): ?><br><span class="cx-muted"><?= e($r['concept']) ?></span><?php endif; ?>
                                <?php if ($r['note'] !== ''): ?><br><span class="cx-nota"><i data-lucide="message-square-text"></i><?= e($r['note']) ?></span><?php endif; ?>
                            </td>
                            <td class="ops-nowrap">
                                <?php if ($isOther): ?>
                                    <span class="inv-type-chip" title="Cuenta por cobrar registrada sin factura">Sin factura</span>
                                    <?php if ($r['doc'] !== 'Sin factura'): ?><br><span class="cx-muted"><?= e($r['doc']) ?></span><?php endif; ?>
                                    <?php if ($r['quote_number'] !== ''): ?><br><span class="cx-muted"><?= e($r['quote_number']) ?><?= $r['quote_pct'] !== null ? ' · ' . e(rtrim(rtrim(number_format((float) $r['quote_pct'], 2), '0'), '.')) . ' %' : '' ?></span><?php endif; ?>
                                <?php else: ?>
                                    <a href="<?= url('crm/facturas.php?action=view&id=' . (int) $r['id']) ?>"><strong><?= e($r['doc']) ?></strong></a>
                                    <?php if ($r['ncf'] !== ''): ?><br><span class="inv-ncf-chip"><?= e($r['ncf']) ?></span><?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <td class="ops-nowrap"><?= e(date_es($r['doc_date'])) ?><br><span class="inv-age-chip inv-age-chip--<?= e(cx_age_tone($r['bucket'])) ?>" title="Días desde la fecha del documento"><?= e((string) $r['age']) ?> días</span></td>
                            <td class="ops-nowrap"><?php if ($r['due_date']): ?><?= e(date_es($r['due_date'])) ?><?php if ($r['overdue_days'] > 0): ?><br><small class="sch-monto--baja"><?= e((string) $r['overdue_days']) ?> d vencida</small><?php endif; ?><?php else: ?><span class="cx-muted">—</span><?php endif; ?></td>
                            <td class="text-right ops-nowrap">
                                <strong><?= money_cur($r['balance'], $r['currency']) ?></strong>
                                <?php if ($r['currency'] === 'USD'): ?><br><small class="cx-muted"><?= money($r['balance_dop']) ?></small><?php endif; ?>
                                <?php if (abs($r['balance'] - $r['total']) > 0.009): ?><br><small class="cx-muted">de <?= money_cur($r['total'], $r['currency']) ?></small><?php endif; ?>
                            </td>
                            <td class="ops-nowrap"><?= $planChip($r['expected'] ?? null) ?></td>
                            <td class="text-right">
                                <div class="crm-row-actions">
                                    <?php if ($canEdit): ?>
                                        <button type="button" class="crm-icon-action" title="Fecha estimada y nota de gestión" aria-label="Seguimiento de <?= e($r['doc']) ?>" @click='$dispatch("cx-seg", <?= e(json_encode($seg, JSON_UNESCAPED_UNICODE)) ?>)'><i data-lucide="calendar-check"></i></button>
                                        <?php if ($isOther): ?>
                                            <button type="button" class="crm-icon-action" title="Registrar abono" @click='$dispatch("cx-abono", <?= e(json_encode(['id' => $r['id'], 'doc' => $r['concept'], 'cliente' => $r['party_name'], 'saldo' => $r['balance'], 'saldoTxt' => money_cur($r['balance'], $r['currency']), 'amount' => number_format($r['balance'], 2, '.', ''), 'paid_at' => $today], JSON_UNESCAPED_UNICODE)) ?>)'><i data-lucide="hand-coins"></i></button>
                                            <button type="button" class="crm-icon-action" title="Corregir" @click='$dispatch("cx-otra", <?= e(json_encode(cx_other_form($r['raw']), JSON_UNESCAPED_UNICODE)) ?>)'><i data-lucide="pencil"></i></button>
                                            <?php if (!empty($payments[$r['id']])): ?><button type="button" class="crm-icon-action" title="Ver abonos (<?= count($payments[$r['id']]) ?>)" @click='$dispatch("cx-abonos", <?= e(json_encode(['id' => $r['id'], 'doc' => $r['concept'], 'cliente' => $r['party_name'], 'cur' => $r['currency']], JSON_UNESCAPED_UNICODE)) ?>)'><i data-lucide="list-checks"></i></button><?php endif; ?>
                                            <button type="button" class="crm-icon-action" title="Ya se facturó o ya no se cobrará" @click='$dispatch("cx-cerrar", <?= e(json_encode(['id' => $r['id'], 'client_id' => $r['party_id'], 'doc' => $r['concept'], 'cliente' => $r['party_name'], 'as' => 'Facturada'], JSON_UNESCAPED_UNICODE)) ?>)'><i data-lucide="archive-restore"></i></button>
                                        <?php else: ?>
                                            <button type="button" class="crm-icon-action" title="Corregir lo que debe: avances que no estaban registrados o rebajas" aria-label="Corregir lo que debe de <?= e($r['doc']) ?>" @click='$dispatch("cx-saldo", <?= e(json_encode(['id' => $r['id'], 'doc' => $r['doc'] . ($r['ncf'] !== '' ? ' · ' . $r['ncf'] : ''), 'cliente' => $r['party_name'], 'cur' => $r['currency'], 'total' => $r['total'], 'neto' => $r['net'], 'abonado' => $r['amount_paid'], 'ajuste' => $r['adjustment'], 'saldo' => $r['balance']], JSON_UNESCAPED_UNICODE)) ?>)'><i data-lucide="pencil-line"></i></button>
                                            <a class="crm-icon-action" href="<?= url('crm/cobro.php?client=' . (int) $r['party_id'] . ($r['currency'] === 'USD' ? '&moneda=USD' : '')) ?>" title="Registrar un cobro de este cliente"><i data-lucide="hand-coins"></i></a>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php if (!$isOther): ?>
                                        <button type="button" class="crm-icon-action" title="Factura en PDF" onclick="crmPdfPreviewOpen('<?= url('crm/factura_pdf.php?id=' . (int) $r['id']) ?>','<?= url('crm/factura_pdf.php?id=' . (int) $r['id'] . '&download=1') ?>','<?= e(addslashes($r['ncf'] ?: $r['doc'])) ?>')"><i data-lucide="file-text"></i></button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                <?php endforeach; ?>
                <?php if ($rows): ?>
                    <tfoot><tr class="cx-total"><th colspan="4" scope="row">Total<?= $hasFilters ? ' filtrado' : '' ?></th><td class="text-right"><strong><?= money($rowsTot['amount']) ?></strong></td><td colspan="2"></td></tr></tfoot>
                <?php endif; ?>
            </table>
            <?php if (!$rows): ?>
                <div class="crm-empty"><i data-lucide="hand-coins" class="h-6 w-6"></i><strong><?= $hasFilters ? 'Sin coincidencias' : 'No hay nada pendiente de cobro' ?></strong><p><?= $hasFilters ? 'Prueba con otros filtros.' : 'Las facturas emitidas con saldo aparecerán aquí solas.' ?></p></div>
            <?php endif; ?>
        </div>

        <?php elseif ($vista === 'clientes'): ?>
        <div class="crm-table-wrap">
            <table class="crm-table crm-data-table cx-table">
                <thead><tr><th>Cliente</th><th class="text-right">Docs.</th><th class="text-right">Por cobrar</th><?php foreach ($bucketLabels as $lbl): ?><th class="text-right"><?= e(str_replace(' días', ' d', $lbl)) ?></th><?php endforeach; ?><th class="text-right">Más antiguo</th><th>Próximo cobro</th></tr></thead>
                <tbody>
                <?php foreach ($byClient as $c): ?>
                    <tr>
                        <td><a href="<?= $link(['vista' => '', 'cliente' => $c['party_id']]) ?>"><strong><?= e($c['name']) ?></strong></a><?php if ($c['has_other']): ?> <span class="inv-type-chip" title="Incluye cuentas sin factura">+ sin factura</span><?php endif; ?><?php if ($c['rnc'] !== ''): ?><br><span class="cx-muted"><?= e($c['rnc']) ?></span><?php endif; ?></td>
                        <td class="text-right"><?= e((string) $c['count']) ?></td>
                        <td class="text-right"><strong><?= money($c['amount']) ?></strong><br><small class="cx-muted"><?= $rowsTot['amount'] > 0 ? e(number_format($c['amount'] / $rowsTot['amount'] * 100, 1)) : '0.0' ?> %</small></td>
                        <?php foreach ($c['buckets'] as $bk => $amt): ?><td class="text-right <?= $amt > 0.009 ? 'cx-b--' . e(cx_age_tone($bk)) : 'cx-muted' ?>"><?= $amt > 0.009 ? e(number_format($amt, 2)) : '—' ?></td><?php endforeach; ?>
                        <td class="text-right"><span class="inv-age-chip inv-age-chip--<?= e(cx_age_tone(cx_age_key($c['max_age']))) ?>"><?= e((string) $c['max_age']) ?> d</span></td>
                        <td class="ops-nowrap"><?= $c['next_expected'] ? e(date_es($c['next_expected'])) : '<span class="cx-muted">—</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <?php if ($byClient): ?>
                <tfoot><tr class="cx-total">
                    <th scope="row">Total (<?= e((string) count($byClient)) ?> clientes)</th>
                    <td class="text-right"><?= e((string) $rowsTot['count']) ?></td>
                    <td class="text-right"><strong><?= money($rowsTot['amount']) ?></strong></td>
                    <?php foreach ($rowsTot['buckets'] as $b): ?><td class="text-right"><strong><?= e(number_format($b['amount'], 2)) ?></strong></td><?php endforeach; ?>
                    <td colspan="2"></td>
                </tr></tfoot>
                <?php endif; ?>
            </table>
            <?php if (!$byClient): ?><div class="crm-empty"><i data-lucide="building-2" class="h-6 w-6"></i><strong>Sin saldos pendientes</strong><p><?= $hasFilters ? 'Prueba con otros filtros.' : 'No hay nada por cobrar.' ?></p></div><?php endif; ?>
        </div>

        <?php else: /* cerradas */ ?>
        <div class="crm-table-wrap">
            <table class="crm-table crm-data-table cx-table">
                <thead><tr><th>Cliente y concepto</th><th>Fecha</th><th class="text-right">Monto</th><th class="text-right">Abonado</th><th>Estado</th><th>Cierre</th><th class="text-right">Acción</th></tr></thead>
                <tbody>
                <?php foreach ($closed as $o): $oc = cx_currency($o['currency']); ?>
                    <tr>
                        <td><strong><?= e($o['c_name'] ?? 'Cliente') ?></strong><br><span class="cx-muted"><?= e($o['concept']) ?><?= $o['reference'] ? ' · ' . e($o['reference']) : '' ?><?= $o['quote_number'] ? ' · ' . e($o['quote_number']) : '' ?></span></td>
                        <td class="ops-nowrap"><?= e(date_es($o['doc_date'])) ?></td>
                        <td class="text-right ops-nowrap"><?= money_cur($o['amount'], $oc) ?></td>
                        <td class="text-right ops-nowrap"><?= money_cur($o['amount_paid'], $oc) ?></td>
                        <td><span class="status-chip <?= e($o['status'] === 'Cobrada' ? 'gas-estado--ok' : ($o['status'] === 'Anulada' ? 'gas-estado--cerrado' : 'gas-estado--curso')) ?>"><?= e($o['status']) ?></span></td>
                        <td><span class="cx-muted"><?= e(date_es($o['closed_at'] ? substr((string) $o['closed_at'], 0, 10) : null)) ?></span><?php if ($o['close_reason']): ?><br><span class="cx-muted"><?= e($o['close_reason']) ?></span><?php endif; ?></td>
                        <td class="text-right">
                            <div class="crm-row-actions">
                                <?php if (!empty($payments[(int) $o['id']])): ?><button type="button" class="crm-icon-action" title="Ver abonos" @click='$dispatch("cx-abonos", <?= e(json_encode(['id' => (int) $o['id'], 'doc' => $o['concept'], 'cliente' => $o['c_name'], 'cur' => $oc], JSON_UNESCAPED_UNICODE)) ?>)'><i data-lucide="list-checks"></i></button><?php endif; ?>
                                <?php if ($canEdit && in_array($o['status'], ['Anulada', 'Facturada'], true)): ?>
                                    <form method="post" style="display:inline" onsubmit="return confirm('¿Volver a poner esta cuenta como pendiente de cobro?');"><?= csrf_field() ?><input type="hidden" name="form" value="reabrir"><input type="hidden" name="id" value="<?= (int) $o['id'] ?>"><button type="submit" class="crm-icon-action" title="Reabrir"><i data-lucide="undo-2"></i></button></form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php if (!$closed): ?><div class="crm-empty"><i data-lucide="archive" class="h-6 w-6"></i><strong>Nada cerrado todavía</strong><p>Las cuentas sin factura que se cobren, se facturen o se anulen quedan aquí.</p></div><?php endif; ?>
        </div>
        <?php endif; ?>
    </article>
</section>

<?php if ($canEdit && $ready): ?>
<!-- Seguimiento: fecha estimada de cobro y nota -->
<div x-data="crmFormModal({source:'',id:0,doc:'',cliente:'',saldo:'',expected:'',note:''})" @cx-seg.window="openEdit($event.detail)">
    <dialog x-ref="dlg" class="crm-modal" @click.self="close()" @cancel.prevent="close()" aria-labelledby="cx-seg-t">
        <form method="post" class="crm-modal__form">
            <?= csrf_field() ?>
            <input type="hidden" name="form" value="seguimiento">
            <input type="hidden" name="source" :value="form.source">
            <input type="hidden" name="id" :value="form.id">
            <header class="crm-modal__head">
                <span class="crm-modal__icon"><i data-lucide="calendar-check"></i></span>
                <div class="crm-modal__titles"><h2 id="cx-seg-t">Seguimiento de cobro</h2><p><span x-text="form.cliente"></span> · <span x-text="form.doc"></span> · saldo <b x-text="form.saldo"></b></p></div>
                <button type="button" class="crm-modal__close" @click="close()" aria-label="Cerrar"><i data-lucide="x"></i></button>
            </header>
            <div class="crm-modal__body">
                <label class="crm-field"><span>Fecha estimada de cobro</span><input type="date" name="expected" x-model="form.expected" class="crm-input"></label>
                <label class="crm-field"><span>Nota de gestión</span><input name="note" x-model="form.note" maxlength="255" class="crm-input" placeholder="Ej. Contabilidad del cliente confirma pago en la quincena"></label>
                <p class="cx-ayuda">Déjala en blanco si todavía no hay fecha. El cambio queda en el historial con tu nombre.</p>
            </div>
            <footer class="crm-modal__foot">
                <button type="button" class="crm-secondary-btn" @click="close()">Cancelar</button>
                <button type="submit" class="crm-primary-btn"><i data-lucide="check" class="h-4 w-4"></i>Guardar</button>
            </footer>
        </form>
    </dialog>
</div>

<!-- Cuenta por cobrar sin factura -->
<div x-data="cxOtraModal()" @cx-otra.window="abrir($event.detail)">
    <dialog x-ref="dlg" class="crm-modal crm-modal--wide" @click.self="close()" @cancel.prevent="close()" aria-labelledby="cx-otra-t">
        <form method="post" class="crm-modal__form">
            <?= csrf_field() ?>
            <input type="hidden" name="form" value="otra">
            <input type="hidden" name="id" :value="form.id">
            <header class="crm-modal__head">
                <span class="crm-modal__icon"><i data-lucide="file-plus-2"></i></span>
                <div class="crm-modal__titles"><h2 id="cx-otra-t" x-text="form.id ? 'Corregir cuenta sin factura' : 'Cuenta por cobrar sin factura'">Cuenta por cobrar sin factura</h2><p>Lo que el cliente debe y todavía no tiene factura en el CRM: un avance de licitación, el resto de una cotización aprobada… Cuando se facture, márcala como facturada para no contarla dos veces.</p></div>
                <button type="button" class="crm-modal__close" @click="close()" aria-label="Cerrar"><i data-lucide="x"></i></button>
            </header>
            <div class="crm-modal__body">
                <div class="crm-form-grid">
                    <label class="crm-field"><span class="required">Cliente</span>
                        <select name="client_id" required x-model="form.client_id" @change="form.quote_id=''" class="crm-select">
                            <option value="">Seleccionar</option>
                            <?php foreach ($clients as $c): ?><option value="<?= (int) $c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
                        </select>
                    </label>
                    <label class="crm-field"><span class="required">Concepto</span><input name="concept" required maxlength="190" x-model="form.concept" class="crm-input" placeholder="Ej. 40 % restante UCIN"></label>
                </div>
                <div class="crm-form-grid" x-show="cotizaciones().length" x-cloak>
                    <label class="crm-field"><span>Cotización aprobada (opcional)</span>
                        <select name="quote_id" x-model="form.quote_id" class="crm-select">
                            <option value="">Sin cotización</option>
                            <template x-for="q in cotizaciones()" :key="q.id"><option :value="String(q.id)" x-text="q.label" :selected="String(q.id) === String(form.quote_id)"></option></template>
                        </select>
                    </label>
                    <label class="crm-field"><span>Porcentaje de la cotización</span>
                        <div style="display:flex;gap:.4rem"><input name="quote_pct" x-model="form.quote_pct" inputmode="decimal" class="crm-input" placeholder="Ej. 40" style="max-width:110px"><button type="button" class="crm-secondary-btn" @click="calcular()" :disabled="!form.quote_id || !form.quote_pct">Calcular monto</button></div>
                        <small class="cx-ayuda" x-show="cotizacion()" x-text="cotizacion() ? 'Total de la cotización: ' + fmt(cotizacion().total, cotizacion().currency) : ''"></small>
                    </label>
                </div>
                <div class="crm-form-grid" style="grid-template-columns:repeat(3,minmax(0,1fr))">
                    <label class="crm-field"><span>Referencia</span><input name="reference" maxlength="80" x-model="form.reference" class="crm-input" placeholder="Licitación, contrato, OC…"></label>
                    <label class="crm-field"><span class="required">Fecha del documento</span><input type="date" name="doc_date" required x-model="form.doc_date" class="crm-input"></label>
                    <label class="crm-field"><span>Vence</span><input type="date" name="due_date" x-model="form.due_date" class="crm-input"></label>
                </div>
                <div class="crm-form-grid" style="grid-template-columns:repeat(3,minmax(0,1fr))">
                    <label class="crm-field"><span>Moneda</span><select name="currency" x-model="form.currency" class="crm-select"><option value="DOP">RD$ pesos</option><option value="USD">US$ dólares</option></select></label>
                    <label class="crm-field" x-show="form.currency === 'USD'" x-cloak><span class="required">Tasa (RD$ por US$)</span><input name="exchange_rate" x-model="form.exchange_rate" inputmode="decimal" class="crm-input"></label>
                    <label class="crm-field"><span class="required">Monto por cobrar</span><input name="amount" required x-model="form.amount" inputmode="decimal" class="crm-input text-right" placeholder="0.00"></label>
                </div>
                <div class="crm-form-grid">
                    <label class="crm-field"><span>Fecha estimada de cobro</span><input type="date" name="expected_collection_date" x-model="form.expected_collection_date" class="crm-input"></label>
                    <label class="crm-field"><span>Nota de gestión</span><input name="collection_note" maxlength="255" x-model="form.collection_note" class="crm-input"></label>
                </div>
                <label class="crm-field"><span>Observaciones</span><textarea name="notes" rows="2" x-model="form.notes" class="crm-input"></textarea></label>
            </div>
            <footer class="crm-modal__foot">
                <button type="button" class="crm-secondary-btn" @click="close()">Cancelar</button>
                <button type="submit" class="crm-primary-btn"><i data-lucide="check" class="h-4 w-4"></i><span x-text="form.id ? 'Guardar cambios' : 'Registrar'">Registrar</span></button>
            </footer>
        </form>
    </dialog>
</div>

<!-- Corregir lo que debe una factura: avance no registrado o rebaja -->
<div x-data="cxSaldoModal()" @cx-saldo.window="abrir($event.detail)">
    <dialog x-ref="dlg" class="crm-modal crm-modal--wide" @click.self="close()" @cancel.prevent="close()" aria-labelledby="cx-saldo-t">
        <form method="post" class="crm-modal__form" @submit="if (!puede()) $event.preventDefault()">
            <?= csrf_field() ?>
            <input type="hidden" name="form" value="saldo">
            <input type="hidden" name="id" :value="form.id">
            <input type="hidden" name="modo" :value="sube() ? 'ajuste' : form.modo">
            <header class="crm-modal__head">
                <span class="crm-modal__icon"><i data-lucide="pencil-line"></i></span>
                <div class="crm-modal__titles"><h2 id="cx-saldo-t">Corregir lo que debe</h2><p><span x-text="form.cliente"></span> · <span x-text="form.doc"></span></p></div>
                <button type="button" class="crm-modal__close" @click="close()" aria-label="Cerrar"><i data-lucide="x"></i></button>
            </header>
            <div class="crm-modal__body">
                <dl class="cx-cifras">
                    <div><dt>Total de la factura</dt><dd x-text="fmt(form.total)"></dd></div>
                    <div x-show="form.neto < form.total - 0.009"><dt>Retenciones, notas y ajustes</dt><dd x-text="'− ' + fmt(form.total - form.neto)"></dd></div>
                    <div><dt>Abonado (registrado)</dt><dd x-text="'− ' + fmt(form.abonado)"></dd></div>
                    <div class="is-saldo"><dt>Debe según el CRM</dt><dd x-text="fmt(form.saldo)"></dd></div>
                </dl>
                <div class="crm-form-grid">
                    <label class="crm-field"><span class="required">Lo que debe de verdad hoy</span>
                        <input name="real" required x-model="form.real" @input="desdeReal()" inputmode="decimal" class="crm-input text-right" autocomplete="off">
                    </label>
                    <label class="crm-field"><span x-text="sube() ? 'Sube' : 'Diferencia (avance o rebaja)'">Diferencia (avance o rebaja)</span>
                        <input x-model="form.monto" @input="desdeMonto()" inputmode="decimal" class="crm-input text-right" autocomplete="off" aria-describedby="cx-saldo-ayuda">
                    </label>
                </div>

                <template x-if="!sube() && dif() > 0.009">
                    <fieldset class="crm-field" style="border:0;padding:0;margin:0">
                        <legend style="font-weight:600;margin-bottom:.35rem">¿Por qué debe menos?</legend>
                        <label class="crm-toggle" style="display:flex;gap:.5rem;align-items:flex-start"><input type="radio" name="cx_saldo_modo" value="abono" x-model="form.modo"><span><b>Dio un avance que no estaba registrado</b><br><small class="cx-muted">Se registra como un cobro de verdad, con su recibo: cuenta en cobros, estado de cuenta y reportes.</small></span></label>
                        <label class="crm-toggle" style="display:flex;gap:.5rem;align-items:flex-start;margin-top:.4rem"><input type="radio" name="cx_saldo_modo" value="ajuste" x-model="form.modo"><span><b>Se le rebaja sin cobrar</b><br><small class="cx-muted">Descuento, redondeo o parte incobrable. Ajuste de cartera: no cambia la factura fiscal.</small></span></label>
                    </fieldset>
                </template>

                <div class="crm-form-grid" style="grid-template-columns:repeat(3,minmax(0,1fr))" x-show="!sube() && dif() > 0.009 && form.modo === 'abono'">
                    <label class="crm-field"><span class="required">Fecha del avance</span><input type="date" name="fecha" max="<?= e($today) ?>" x-model="form.fecha" class="crm-input" :required="!sube() && form.modo === 'abono'"></label>
                    <label class="crm-field"><span>Forma de pago</span><select name="metodo" x-model="form.metodo" class="crm-select"><?php foreach (invoice_payment_methods() as $pm): ?><option><?= e($pm) ?></option><?php endforeach; ?></select></label>
                    <label class="crm-field"><span>Referencia</span><input name="referencia" maxlength="120" x-model="form.referencia" class="crm-input" placeholder="No. de transferencia o cheque"></label>
                </div>
                <label class="crm-field" x-show="sube() || dif() > 0.009"><span :class="(sube() || form.modo === 'ajuste') ? 'required' : ''" x-text="sube() ? 'Por qué vuelve a subir' : (form.modo === 'ajuste' ? 'Motivo de la rebaja' : 'Nota (opcional)')">Nota</span>
                    <input name="motivo" maxlength="200" x-model="form.motivo" class="crm-input" :required="sube() || form.modo === 'ajuste'">
                </label>

                <p class="cx-ayuda" id="cx-saldo-ayuda" x-text="resumen()"></p>
            </div>
            <footer class="crm-modal__foot">
                <button type="button" class="crm-secondary-btn" @click="close()">Cancelar</button>
                <button type="submit" class="crm-primary-btn" :disabled="!puede()"><i data-lucide="check" class="h-4 w-4"></i><span x-text="sube() ? 'Deshacer ajuste' : (form.modo === 'ajuste' ? 'Aplicar rebaja' : 'Registrar avance')">Registrar avance</span></button>
            </footer>
        </form>
    </dialog>
</div>

<!-- Abono a una cuenta sin factura -->
<div x-data="crmFormModal({id:0,doc:'',cliente:'',saldoTxt:'',amount:'',paid_at:'<?= e($today) ?>',method:'Transferencia',reference:'',note:''})" @cx-abono.window="openEdit($event.detail)">
    <dialog x-ref="dlg" class="crm-modal" @click.self="close()" @cancel.prevent="close()" aria-labelledby="cx-abono-t">
        <form method="post" class="crm-modal__form">
            <?= csrf_field() ?>
            <input type="hidden" name="form" value="abono">
            <input type="hidden" name="id" :value="form.id">
            <header class="crm-modal__head">
                <span class="crm-modal__icon"><i data-lucide="hand-coins"></i></span>
                <div class="crm-modal__titles"><h2 id="cx-abono-t">Registrar abono</h2><p><span x-text="form.cliente"></span> · <span x-text="form.doc"></span> · saldo <b x-text="form.saldoTxt"></b></p></div>
                <button type="button" class="crm-modal__close" @click="close()" aria-label="Cerrar"><i data-lucide="x"></i></button>
            </header>
            <div class="crm-modal__body">
                <div class="crm-form-grid">
                    <label class="crm-field"><span class="required">Monto recibido</span><input name="amount" required x-model="form.amount" inputmode="decimal" class="crm-input text-right"></label>
                    <label class="crm-field"><span class="required">Fecha</span><input type="date" name="paid_at" required max="<?= e($today) ?>" x-model="form.paid_at" class="crm-input"></label>
                </div>
                <div class="crm-form-grid">
                    <label class="crm-field"><span>Forma de pago</span><select name="method" x-model="form.method" class="crm-select"><?php foreach (invoice_payment_methods() as $pm): ?><option><?= e($pm) ?></option><?php endforeach; ?></select></label>
                    <label class="crm-field"><span>Referencia</span><input name="reference" maxlength="120" x-model="form.reference" class="crm-input" placeholder="No. de transferencia o cheque"></label>
                </div>
                <label class="crm-field"><span>Nota</span><input name="note" maxlength="255" x-model="form.note" class="crm-input"></label>
                <p class="cx-ayuda">Si con este abono el saldo llega a cero, la cuenta pasa a «Cobrada».</p>
            </div>
            <footer class="crm-modal__foot">
                <button type="button" class="crm-secondary-btn" @click="close()">Cancelar</button>
                <button type="submit" class="crm-primary-btn"><i data-lucide="check" class="h-4 w-4"></i>Registrar abono</button>
            </footer>
        </form>
    </dialog>
</div>

<!-- Cerrar sin cobrar: facturada o anulada -->
<div x-data="cxCerrarModal()" @cx-cerrar.window="openEdit($event.detail)">
    <dialog x-ref="dlg" class="crm-modal" @click.self="close()" @cancel.prevent="close()" aria-labelledby="cx-cerrar-t">
        <form method="post" class="crm-modal__form">
            <?= csrf_field() ?>
            <input type="hidden" name="form" value="cerrar">
            <input type="hidden" name="id" :value="form.id">
            <header class="crm-modal__head">
                <span class="crm-modal__icon"><i data-lucide="archive-restore"></i></span>
                <div class="crm-modal__titles"><h2 id="cx-cerrar-t">Sacar de lo pendiente</h2><p><span x-text="form.cliente"></span> · <span x-text="form.doc"></span></p></div>
                <button type="button" class="crm-modal__close" @click="close()" aria-label="Cerrar"><i data-lucide="x"></i></button>
            </header>
            <div class="crm-modal__body">
                <fieldset class="crm-field" style="border:0;padding:0;margin:0">
                    <legend style="font-weight:600;margin-bottom:.35rem">¿Qué pasó con esta cuenta?</legend>
                    <label class="crm-toggle" style="display:flex;gap:.5rem;align-items:flex-start"><input type="radio" name="as" value="Facturada" x-model="form.as"><span><b>Ya se facturó en el CRM</b><br><small class="cx-muted">El saldo lo lleva ahora esa factura: así no se cuenta dos veces.</small></span></label>
                    <label class="crm-toggle" style="display:flex;gap:.5rem;align-items:flex-start;margin-top:.4rem"><input type="radio" name="as" value="Anulada" x-model="form.as"><span><b>Ya no se cobrará</b><br><small class="cx-muted">Se registró por error o el acuerdo cambió.</small></span></label>
                </fieldset>
                <label class="crm-field" x-show="form.as === 'Facturada'"><span class="required">Factura que la sustituye</span>
                    <select name="invoice_id" class="crm-select" :required="form.as === 'Facturada'">
                        <option value="">Seleccionar</option>
                        <template x-for="i in facturas()" :key="i.id"><option :value="i.id" x-text="i.label"></option></template>
                    </select>
                    <small class="cx-ayuda" x-show="!facturas().length">Este cliente no tiene facturas emitidas. Emítela primero en Facturación.</small>
                </label>
                <label class="crm-field"><span :class="form.as === 'Anulada' ? 'required' : ''">Motivo</span><input name="reason" maxlength="255" class="crm-input" :required="form.as === 'Anulada'"></label>
            </div>
            <footer class="crm-modal__foot">
                <button type="button" class="crm-secondary-btn" @click="close()">Cancelar</button>
                <button type="submit" class="crm-primary-btn"><i data-lucide="check" class="h-4 w-4"></i>Confirmar</button>
            </footer>
        </form>
    </dialog>
</div>
<?php endif; ?>

<!-- Abonos registrados de una cuenta sin factura -->
<div x-data="cxAbonosModal()" @cx-abonos.window="openEdit($event.detail)">
    <dialog x-ref="dlg" class="crm-modal" @click.self="close()" @cancel.prevent="close()" aria-labelledby="cx-abonos-t">
        <div class="crm-modal__form">
            <header class="crm-modal__head">
                <span class="crm-modal__icon"><i data-lucide="list-checks"></i></span>
                <div class="crm-modal__titles"><h2 id="cx-abonos-t">Abonos recibidos</h2><p><span x-text="form.cliente"></span> · <span x-text="form.doc"></span></p></div>
                <button type="button" class="crm-modal__close" @click="close()" aria-label="Cerrar"><i data-lucide="x"></i></button>
            </header>
            <div class="crm-modal__body">
                <template x-for="p in lista()" :key="p.id">
                    <div class="cx-abono">
                        <div><b x-text="fmt(p.monto, form.cur)"></b> · <span x-text="p.fecha"></span><span x-show="p.metodo" x-text="' · ' + p.metodo"></span><span x-show="p.ref" x-text="' · ' + p.ref"></span><br><small class="cx-muted" x-text="(p.nota ? p.nota + ' · ' : '') + (p.por ? 'registró ' + p.por : '')"></small></div>
                        <?php if ($canEdit): ?>
                        <form method="post" class="cx-abono__anular" onsubmit="return confirm('¿Anular este abono? El monto vuelve al saldo de la cuenta.');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="form" value="abono_anular">
                            <input type="hidden" name="payment_id" :value="p.id">
                            <input name="reason" required maxlength="255" class="crm-input" placeholder="Motivo para anular" aria-label="Motivo para anular el abono">
                            <button type="submit" class="crm-icon-action crm-icon-action--danger" title="Anular abono"><i data-lucide="ban"></i></button>
                        </form>
                        <?php endif; ?>
                    </div>
                </template>
            </div>
            <footer class="crm-modal__foot"><button type="button" class="crm-secondary-btn" @click="close()">Cerrar</button></footer>
        </div>
    </dialog>
</div>

<script>
window.CX = {
    quotes: <?= json_encode((object) $quotes, $jsonFlags) ?>,
    invoices: <?= json_encode((object) $invoiceChoices, $jsonFlags) ?>,
    payments: <?= json_encode((object) $payments, $jsonFlags) ?>,
    today: <?= json_encode($today) ?>
};
window.cxFmt = function (v, cur) {
    var n = Number(v || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    return (cur === 'USD' ? 'US$ ' : 'RD$ ') + n;
};
window.cxOtraModal = function () {
    var base = { id: 0, client_id: '', quote_id: '', quote_pct: '', concept: '', reference: '', doc_date: window.CX.today, due_date: '', currency: 'DOP', exchange_rate: '', amount: '', expected_collection_date: '', collection_note: '', notes: '' };
    var m = window.crmFormModal(base);
    m.abrir = function (d) { if (d && d.id) { this.openEdit(d); } else { this.openNew(); } };
    m.cotizaciones = function () { return (window.CX.quotes[this.form.client_id] || []); };
    m.cotizacion = function () { var id = String(this.form.quote_id); return this.cotizaciones().find(function (q) { return String(q.id) === id; }) || null; };
    m.fmt = window.cxFmt;
    m.calcular = function () {
        var q = this.cotizacion(); var pct = window.crmParseAmount ? window.crmParseAmount(this.form.quote_pct) : parseFloat(this.form.quote_pct);
        if (!q || !(pct > 0)) { return; }
        this.form.amount = (Math.round(q.total * pct) / 100).toFixed(2);
        this.form.currency = q.currency;
    };
    return m;
};
window.cxCerrarModal = function () {
    var m = window.crmFormModal({ id: 0, client_id: 0, doc: '', cliente: '', as: 'Facturada' });
    m.facturas = function () { return (window.CX.invoices[this.form.client_id] || []); };
    return m;
};
window.cxSaldoModal = function () {
    var num = function (v) { return window.crmParseAmount ? window.crmParseAmount(v) : parseFloat(String(v).replace(/,/g, '')); };
    var r2 = function (v) { return Math.round(v * 100) / 100; };
    var m = window.crmFormModal({ id: 0, doc: '', cliente: '', cur: 'DOP', total: 0, neto: 0, abonado: 0, ajuste: 0, saldo: 0, real: '', monto: '', modo: 'abono', fecha: window.CX.today, metodo: 'Transferencia', referencia: '', motivo: '' });
    m.fmt = function (v) { return window.cxFmt(v, this.form.cur); };
    m.abrir = function (d) {
        this.openEdit(Object.assign({}, d, { real: Number(d.saldo).toFixed(2), monto: '0.00', modo: 'abono', fecha: window.CX.today, metodo: 'Transferencia', referencia: '', motivo: '' }));
    };
    m.realNum = function () { var v = num(this.form.real); return isNaN(v) ? null : r2(v); };
    m.dif = function () { var v = this.realNum(); return v === null ? 0 : r2(this.form.saldo - v); };
    m.sube = function () { return this.dif() < -0.009; };
    m.desdeReal = function () { var v = this.realNum(); this.form.monto = v === null ? '' : r2(this.form.saldo - v).toFixed(2); };
    m.desdeMonto = function () { var v = num(this.form.monto); if (!isNaN(v)) { this.form.real = r2(this.form.saldo - v).toFixed(2); } };
    m.puede = function () {
        var v = this.realNum();
        if (v === null || v < 0 || Math.abs(this.dif()) < 0.009) { return false; }
        if (this.sube()) { return -this.dif() <= this.form.ajuste + 0.009 && this.form.motivo.trim() !== ''; }
        if (this.form.modo === 'ajuste') { return this.form.motivo.trim() !== ''; }
        return !!this.form.fecha && this.form.fecha <= window.CX.today;
    };
    m.resumen = function () {
        var v = this.realNum();
        if (v === null) { return 'Escribe una cantidad válida.'; }
        if (v < 0) { return 'Lo que debe no puede ser negativo.'; }
        if (Math.abs(this.dif()) < 0.009) { return 'Escribe lo que debe de verdad, o el monto del avance en «Diferencia».'; }
        if (this.sube()) {
            return this.form.ajuste > 0.009
                ? ('Solo se puede subir deshaciendo su ajuste de cartera, hasta ' + this.fmt(this.form.ajuste) + '. Un abono mal registrado se corrige anulando su recibo en Facturación.')
                : 'Para que deba más hay que anular o corregir sus recibos en Facturación: aquí no hay ajuste que deshacer.';
        }
        return this.form.modo === 'ajuste'
            ? ('Se rebaja ' + this.fmt(this.dif()) + ' sin cobro. Quedará debiendo ' + this.fmt(v) + '.')
            : ('Se registra un avance de ' + this.fmt(this.dif()) + ' con su recibo. Quedará debiendo ' + this.fmt(v) + '.');
    };
    return m;
};
window.cxAbonosModal = function () {
    var m = window.crmFormModal({ id: 0, doc: '', cliente: '', cur: 'DOP' });
    m.lista = function () { return (window.CX.payments[this.form.id] || []); };
    m.fmt = window.cxFmt;
    return m;
};
</script>
<?php require_once __DIR__ . '/../includes/crm_footer.php'; ?>
