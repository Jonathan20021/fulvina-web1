<?php
/**
 * Reporte gerencial de UNA página: cuánto se debe, quién lo debe y cuánto
 * tiempo lleva pendiente.
 *
 *   ?tipo=cxc  cuentas por cobrar por cliente (pedido de la dirección)
 *   ?tipo=cxp  cuentas por pagar por proveedor
 *
 * Una página siempre: si hay más filas de las que caben, las más pequeñas se
 * agrupan en «Otros». La antigüedad se cuenta desde la fecha del documento.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

$tipo = ($_GET['tipo'] ?? 'cxc') === 'cxp' ? 'cxp' : 'cxc';
if ($tipo === 'cxc') {
    require_cartera();
    if (db(false)) { ensure_invoice_schema(); ensure_cxc_schema(); }
    $items = cxc_items();
} else {
    require_cxp();
    if (db(false)) { ensure_cxp_schema(); }
    $items = cxp_items();
}

use Dompdf\Dompdf;
use Dompdf\Options;

const CX_MAX_ROWS = 26;

$tot = cx_totals($items);
$parties = cx_by_party($items);
$nParties = count($parties);
if ($nParties > CX_MAX_ROWS) {
    $keep = array_slice($parties, 0, CX_MAX_ROWS - 1);
    $rest = array_slice($parties, CX_MAX_ROWS - 1);
    $otros = ['party_id' => 0, 'name' => 'Otros ' . count($rest) . ($tipo === 'cxc' ? ' clientes' : ' proveedores'), 'rnc' => '', 'count' => 0, 'amount' => 0.0, 'buckets' => array_fill_keys(array_keys(cx_age_buckets()), 0.0), 'max_age' => 0, 'has_other' => false, 'is_rest' => true];
    foreach ($rest as $r) {
        $otros['count'] += $r['count'];
        $otros['amount'] += $r['amount'];
        $otros['max_age'] = max($otros['max_age'], $r['max_age']);
        $otros['has_other'] = $otros['has_other'] || $r['has_other'];
        foreach ($r['buckets'] as $k => $v) {
            $otros['buckets'][$k] += $v;
        }
    }
    $parties = [...$keep, $otros];
}

$isCxc = $tipo === 'cxc';
$h = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$n = fn ($v) => number_format((float) $v, 2, '.', ',');
$m = fn ($v) => 'RD$ ' . number_format((float) $v, 2, '.', ',');
$pct = fn (float $v) => $tot['amount'] > 0.009 ? number_format($v / $tot['amount'] * 100, 1) . '%' : '0.0%';
$labels = ['0-30' => '0–30', '31-60' => '31–60', '61-90' => '61–90', '91-120' => '91–120', '120+' => '+120'];
$tone = [
    '0-30'   => ['#016627', '#e7f4ec'],
    '31-60'  => ['#7a5a12', '#fbf3df'],
    '61-90'  => ['#92660a', '#f8e7bf'],
    '91-120' => ['#b42318', '#fbe1e1'],
    '120+'   => ['#8f1620', '#f5c9cc'],
];
$ageTone = fn (int $d) => $tone[cx_age_key($d)][0];

/* Lectura rápida: tres frases que la dirección no tenga que calcular. */
$mas90 = $tot['buckets']['91-120']['amount'] + $tot['buckets']['120+']['amount'];
$lectura = [];
if ($tot['amount'] > 0.009) {
    if ($mas90 > 0.009) {
        $lectura[] = 'El <b>' . $h($pct($mas90)) . '</b> del saldo (' . $h($m($mas90)) . ') tiene más de 90 días.';
    } else {
        $viejo = array_reduce($items, fn ($c, $it) => $c === null || $it['age'] > $c['age'] ? $it : $c);
        $lectura[] = 'Nada pasa de 90 días. El documento más antiguo tiene <b>' . (int) $viejo['age'] . ' días</b> (' . $h(cx_nombre($viejo['party_name'])) . ', ' . $h($viejo['doc']) . ').';
    }
    $top = array_slice(array_filter($parties, fn ($p) => empty($p['is_rest'])), 0, 3);
    if (count($top) >= 2) {
        $topSum = array_sum(array_column($top, 'amount'));
        $lectura[] = 'Los ' . count($top) . ' mayores ' . ($isCxc ? 'clientes' : 'proveedores') . ' concentran el <b>' . $h($pct($topSum)) . '</b>: ' . $h(implode(', ', array_map(fn ($p) => cx_nombre($p['name']), $top))) . '.';
    }
    if ($isCxc) {
        $lectura[] = $tot['nodate_count'] > 0
            ? $h($m($tot['nodate'])) . ' (' . $tot['nodate_count'] . ' documento' . ($tot['nodate_count'] === 1 ? '' : 's') . ') no tiene fecha estimada de cobro' . ($tot['broken_count'] > 0 ? '; ' . $tot['broken_count'] . ' ya pasaron la fecha estimada' : '') . '.'
            : 'Todos los documentos tienen fecha estimada de cobro' . ($tot['broken_count'] > 0 ? '; ' . $tot['broken_count'] . ' ya la pasaron' : '') . '.';
    } else {
        $vence7 = 0.0;
        $vence7n = 0;
        foreach ($items as $it) {
            if ($it['days_to_due'] !== null && $it['days_to_due'] >= 0 && $it['days_to_due'] <= 7) {
                $vence7 += $it['balance_dop'];
                $vence7n++;
            }
        }
        $lectura[] = 'En los próximos 7 días vencen ' . $h($m($vence7)) . ' (' . $vence7n . ' factura' . ($vence7n === 1 ? '' : 's') . ').';
    }
}
$hasOther = $isCxc && array_filter($parties, fn ($p) => $p['has_other']);

$logoData = '';
$logoPath = __DIR__ . '/../' . APP_LOGO;
if (is_file($logoPath)) {
    $logoData = 'data:image/png;base64,' . base64_encode((string) file_get_contents($logoPath));
}

ob_start();
?>
<!doctype html>
<html lang="es"><head><meta charset="utf-8"><style>
    * { font-family: "DejaVu Sans", sans-serif; }
    @page { margin: 26px 28px 46px; }
    body { margin: 0; color: #0e1a28; font-size: 9px; line-height: 1.35; }
    .muted { color: #56697b; }
    .r { text-align: right; }
    .accent { height: 5px; background: #027F31; }
    .head { width: 100%; border-collapse: collapse; margin-top: 12px; }
    .head td { vertical-align: top; }
    .brand { font-size: 13px; font-weight: bold; color: #027F31; }
    .brand-sub { color: #56697b; font-size: 8px; }
    .label { color: #8696a6; font-size: 8px; letter-spacing: 2px; text-transform: uppercase; }
    .title { font-size: 17px; font-weight: bold; }
    .meta { margin-top: 3px; color: #56697b; font-size: 8.5px; }
    .kpis { width: 100%; border-collapse: collapse; margin-top: 12px; }
    .kpis td.c { width: 25%; padding: 0 3px; vertical-align: top; }
    .kpis td.c:first-child { padding-left: 0; }
    .kpis td.c:last-child { padding-right: 0; }
    .kpi { border: 1px solid #e3eaf1; border-radius: 6px; padding: 7px 9px; }
    .kpi .k { color: #8696a6; font-size: 7.4px; text-transform: uppercase; letter-spacing: .5px; }
    .kpi .v { font-size: 13px; font-weight: bold; margin-top: 2px; }
    .kpi .s { color: #56697b; font-size: 7.6px; }
    .dist { width: 100%; border-collapse: collapse; margin-top: 11px; }
    .dist td { height: 11px; padding: 0; }
    .dist-l { width: 100%; border-collapse: collapse; margin-top: 3px; }
    .dist-l td { font-size: 7.6px; color: #56697b; padding: 0 6px 0 0; }
    .dot { display: inline-block; width: 7px; height: 7px; border-radius: 2px; margin-right: 3px; }
    .lectura { margin-top: 9px; padding: 6px 9px; background: #f5faf6; border-left: 3px solid #027F31; font-size: 8.4px; }
    .lectura div { margin: 1px 0; }
    table.t { width: 100%; border-collapse: collapse; margin-top: 10px; }
    table.t th { background: #f1f8f3; color: #41515f; font-size: 7.3px; text-transform: uppercase; letter-spacing: .3px; padding: 5px 4px; border-bottom: 1px solid #d8e6dd; text-align: left; }
    table.t td { padding: 4.2px 4px; border-bottom: 1px solid #eef3f8; font-size: 8px; vertical-align: top; }
    table.t th.r, table.t td.r { text-align: right; }
    table.t td.name { font-size: 8.3px; }
    table.t tr.rest td { color: #56697b; font-style: italic; }
    table.t tr.total td { background: #f1f8f3; font-weight: bold; border-top: 1.5px solid #027F31; border-bottom: 0; font-size: 8.2px; }
    table.t tr.share td { color: #56697b; font-size: 7.4px; border-bottom: 0; }
    .zero { color: #b8c4cf; }
    .notes { margin-top: 9px; color: #56697b; font-size: 7.4px; line-height: 1.45; }
    .foot { position: fixed; left: 0; right: 0; bottom: -32px; border-top: 1.5px solid #027F31; padding-top: 5px; color: #56697b; font-size: 7.4px; }
    .foot b { color: #027F31; }
</style></head>
<body>
    <div class="foot"><b><?= $h(APP_LEGAL) ?></b> · <?= $isCxc ? 'Cuentas por cobrar' : 'Cuentas por pagar' ?> · generado el <?= $h(date('d/m/Y H:i')) ?> por <?= $h(current_user()['name'] ?? '') ?> · Confidencial, uso de la dirección</div>

    <div class="accent"></div>
    <table class="head"><tr>
        <td style="width:58%;">
            <table><tr>
                <?php if ($logoData): ?><td style="width:46px;vertical-align:top;"><img src="<?= $logoData ?>" style="width:40px;"></td><?php endif; ?>
                <td style="vertical-align:top;padding-top:2px;">
                    <div class="brand"><?= $h(sin_viudas(APP_LEGAL)) ?></div>
                    <?php if (APP_RNC !== ''): ?><div class="brand-sub">RNC <?= $h(APP_RNC) ?></div><?php endif; ?>
                </td>
            </tr></table>
        </td>
        <td style="width:42%;text-align:right;">
            <div class="label"><?= $isCxc ? 'Cuentas por cobrar' : 'Cuentas por pagar' ?></div>
            <div class="title">Resumen gerencial</div>
            <div class="meta">Saldos al <b><?= $h(date_long_es(date('Y-m-d'))) ?></b></div>
        </td>
    </tr></table>

    <table class="kpis"><tr>
        <td class="c"><div class="kpi" style="border-color:#027F31;">
            <div class="k">Total por <?= $isCxc ? 'cobrar' : 'pagar' ?></div>
            <div class="v" style="color:#027F31;"><?= $h($m($tot['amount'])) ?></div>
            <div class="s"><?= $tot['count'] ?> documento<?= $tot['count'] === 1 ? '' : 's' ?> · <?= $nParties ?> <?= $isCxc ? 'cliente' : 'proveedor' ?><?= $nParties === 1 ? '' : ($isCxc ? 's' : 'es') ?></div>
        </div></td>
        <td class="c"><div class="kpi">
            <div class="k">Vencido</div>
            <div class="v" style="color:<?= $tot['overdue'] > 0.009 ? '#b42318' : '#0e1a28' ?>;"><?= $h($m($tot['overdue'])) ?></div>
            <div class="s"><?= $h($pct($tot['overdue'])) ?> del total · <?= $tot['overdue_count'] ?> doc.</div>
        </div></td>
        <td class="c"><div class="kpi">
            <div class="k">Más de 90 días</div>
            <div class="v" style="color:<?= $mas90 > 0.009 ? '#b42318' : '#0e1a28' ?>;"><?= $h($m($mas90)) ?></div>
            <div class="s"><?= $h($pct($mas90)) ?> del total</div>
        </div></td>
        <td class="c"><div class="kpi">
            <div class="k">Antigüedad media</div>
            <div class="v"><?= $tot['weighted_age'] ?> días</div>
            <div class="s">ponderada por monto</div>
        </div></td>
    </tr></table>

    <?php if ($tot['amount'] > 0.009): ?>
        <table class="dist"><tr>
            <?php foreach ($tot['buckets'] as $k => $b): if ($b['amount'] <= 0.009) { continue; } ?>
                <td style="width:<?= number_format(max(0.6, $b['amount'] / $tot['amount'] * 100), 2, '.', '') ?>%;background:<?= $tone[$k][0] ?>;"></td>
            <?php endforeach; ?>
        </tr></table>
        <table class="dist-l"><tr>
            <?php foreach ($tot['buckets'] as $k => $b): ?>
                <td><span class="dot" style="background:<?= $tone[$k][0] ?>;"></span><?= $h($labels[$k]) ?> días: <b style="color:#0e1a28;"><?= $h($pct($b['amount'])) ?></b></td>
            <?php endforeach; ?>
        </tr></table>
    <?php endif; ?>

    <?php if ($lectura): ?>
        <div class="lectura"><?php foreach ($lectura as $l): ?><div>• <?= $l ?></div><?php endforeach; ?></div>
    <?php endif; ?>

    <table class="t">
        <thead><tr>
            <th style="width:3%">#</th>
            <th style="width:27%"><?= $isCxc ? 'Cliente' : 'Proveedor' ?></th>
            <th class="r" style="width:4%">Doc.</th>
            <th class="r" style="width:12.5%">Saldo RD$</th>
            <th class="r" style="width:5.5%">%</th>
            <?php foreach ($labels as $k => $l): ?><th class="r" style="width:8.6%;color:<?= $tone[$k][0] ?>;"><?= $h($l) ?> d</th><?php endforeach; ?>
            <th class="r" style="width:5%">Días*</th>
        </tr></thead>
        <tbody>
        <?php foreach ($parties as $i => $p): ?>
            <tr class="<?= !empty($p['is_rest']) ? 'rest' : '' ?>">
                <td class="muted"><?= empty($p['is_rest']) ? $i + 1 : '' ?></td>
                <td class="name"><?= $h($p['name']) ?><?= ($isCxc && $p['has_other']) ? ' †' : '' ?></td>
                <td class="r"><?= (int) $p['count'] ?></td>
                <td class="r"><b><?= $h($n($p['amount'])) ?></b></td>
                <td class="r muted"><?= $h($pct($p['amount'])) ?></td>
                <?php foreach ($p['buckets'] as $k => $v): ?><td class="r"><?= $v > 0.009 ? $h($n($v)) : '<span class="zero">—</span>' ?></td><?php endforeach; ?>
                <td class="r" style="color:<?= $ageTone((int) $p['max_age']) ?>;font-weight:bold;"><?= (int) $p['max_age'] ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$parties): ?>
            <tr><td colspan="11" class="muted" style="padding:14px 4px;">No hay saldos pendientes de <?= $isCxc ? 'cobro' : 'pago' ?>.</td></tr>
        <?php endif; ?>
        </tbody>
        <?php if ($parties): ?>
        <tr class="total">
            <td></td>
            <td>Total</td>
            <td class="r"><?= $tot['count'] ?></td>
            <td class="r"><?= $h($n($tot['amount'])) ?></td>
            <td class="r">100%</td>
            <?php foreach ($tot['buckets'] as $b): ?><td class="r"><?= $h($n($b['amount'])) ?></td><?php endforeach; ?>
            <td></td>
        </tr>
        <tr class="share">
            <td></td><td>Proporción del saldo</td><td></td><td></td><td></td>
            <?php foreach ($tot['buckets'] as $b): ?><td class="r"><?= $h($pct($b['amount'])) ?></td><?php endforeach; ?>
            <td></td>
        </tr>
        <?php endif; ?>
    </table>

    <div class="notes">
        Antigüedad: días desde la fecha de cada documento hasta hoy. *Días: antigüedad del documento más antiguo de cada <?= $isCxc ? 'cliente' : 'proveedor' ?>.
        <?php if ($isCxc): ?>
            Incluye facturas emitidas con saldo (neto de abonos, retenciones y notas de crédito) y cuentas por cobrar registradas sin factura<?= $hasOther ? ' († anticipos, avances de licitación o saldos de cotizaciones aprobadas)' : '' ?>. No incluye proformas, borradores ni anuladas.
        <?php else: ?>
            Incluye facturas de proveedores pendientes, netas de pagos y de las retenciones que la empresa practica. No incluye anuladas.
        <?php endif; ?>
        Montos en RD$; lo registrado en US$ se convierte con la tasa de cada documento. Vencido: documentos cuya fecha de vencimiento ya pasó.
    </div>
</body></html>
<?php
$html = (string) ob_get_clean();

$options = new Options();
$options->set('isRemoteEnabled', false); // el logo va incrustado; nada se descarga
$options->set('defaultFont', 'DejaVu Sans');
$options->set('dpi', 96);
$dompdf = new Dompdf($options);
$dompdf->loadHtml($html, 'UTF-8');
$dompdf->setPaper('A4', 'portrait');
$dompdf->render();

$canvas = $dompdf->getCanvas();
$font = $dompdf->getFontMetrics()->getFont('DejaVu Sans', 'normal');
if ($font) {
    $canvas->page_text($canvas->get_width() - 92, $canvas->get_height() - 22, 'Página {PAGE_NUM} de {PAGE_COUNT}', $font, 7, [0.34, 0.41, 0.49]);
}

$dompdf->stream(($isCxc ? 'CxC' : 'CxP') . '-resumen-gerencial-' . date('Y-m-d') . '.pdf', ['Attachment' => isset($_GET['download']) ? 1 : 0]);
exit;
