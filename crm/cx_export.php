<?php
/**
 * Export a Excel de lo pendiente, con el formato del cuadro que llevaba Cobros:
 * un bloque por mes de origen con su subtotal, y por documento el cliente, el
 * monto, la antigüedad y la fecha estimada.
 *
 *   ?tipo=cxc  cuentas por cobrar (permiso de cartera)
 *   ?tipo=cxp  cuentas por pagar  (permiso de cuentas por pagar)
 *
 * CSV UTF-8 con BOM y separador ';', como el export de cartera: Excel en
 * español lo abre en columnas sin asistente.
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
$isCxc = $tipo === 'cxc';
$tot = cx_totals($items);

$filename = ($isCxc ? 'Cuentas-por-cobrar-' : 'Cuentas-por-pagar-') . date('Y-m-d') . '.csv';
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");
$put = static function (array $row) use ($out): void {
    /* Escape '' (RFC 4180): con el '\\' por defecto, una comilla precedida de
       barra no se dobla y Excel cerraría la celda ahí, dejando pasar una fórmula. */
    fputcsv($out, array_map(static fn ($v) => is_string($v) ? cx_csv_text($v) : $v, $row), ';', '"', '');
};
$num = static fn ($v) => number_format((float) $v, 2, '.', '');
log_activity($isCxc ? 'cxc' : 'cxp', null, 'exportado', count($items) . ' documentos');

$put([APP_LEGAL . ' — ' . ($isCxc ? 'Cuentas por cobrar' : 'Cuentas por pagar') . ' al ' . date('d/m/Y')]);
$put(['Generado', date('d/m/Y H:i'), 'Por', (string) (current_user()['name'] ?? '')]);
$put(['Criterio', 'Antigüedad en días desde la fecha del documento; saldo neto de ' . ($isCxc ? 'abonos, retenciones y notas de crédito' : 'pagos y retenciones') . '; USD convertido a RD$ con la tasa del documento']);
$put([]);

$put(['RESUMEN POR ANTIGÜEDAD']);
$put(['Tramo', 'Documentos', 'Saldo RD$']);
foreach ($tot['buckets'] as $b) {
    $put([$b['label'], $b['count'], $num($b['amount'])]);
}
$put(['TOTAL', $tot['count'], $num($tot['amount'])]);
$put([]);

$put(['RESUMEN POR ' . ($isCxc ? 'CLIENTE' : 'PROVEEDOR')]);
$put([$isCxc ? 'Cliente' : 'Proveedor', 'RNC', 'Documentos', 'Saldo RD$', ...array_values(cx_age_buckets()), 'Días del más antiguo']);
foreach (cx_by_party($items) as $p) {
    $put([$p['name'], $p['rnc'], $p['count'], $num($p['amount']), ...array_map($num, array_values($p['buckets'])), $p['max_age']]);
}
$put([]);

usort($items, fn ($a, $b) => strcmp($a['doc_date'], $b['doc_date']) ?: strcmp($a['key'], $b['key']));
$put(['DETALLE POR MES']);
$head = $isCxc
    ? ['Mes', 'Cliente', 'Origen', 'Documento', 'NCF', 'Concepto', 'Fecha', 'Días', 'Vence', 'Días vencida', 'Moneda', 'Saldo', 'Saldo RD$', 'Fecha estimada', 'Nota de gestión']
    : ['Mes', 'Proveedor', 'Categoría', 'Documento', 'NCF', 'Concepto', 'Fecha', 'Días', 'Vence', 'Días vencida', 'Moneda', 'Saldo', 'Saldo RD$', 'Pago programado', 'Total factura'];
$put($head);
$mes = null;
$sub = 0.0;
foreach ($items as $it) {
    $ym = substr($it['doc_date'], 0, 7);
    if ($mes !== null && $ym !== $mes) {
        $put(['Subtotal ' . cx_month_label($mes), '', '', '', '', '', '', '', '', '', '', '', $num($sub)]);
        $sub = 0.0;
    }
    $mes = $ym;
    $sub += $it['balance_dop'];
    $put([
        cx_month_label($ym),
        $it['party_name'],
        $isCxc ? ($it['source'] === 'otra' ? 'Sin factura' : 'Factura') : ($it['category'] ?? ''),
        $it['doc'],
        $it['ncf'],
        $it['concept'],
        date_es($it['doc_date']),
        $it['age'],
        $it['due_date'] ? date_es($it['due_date']) : '',
        $it['overdue_days'],
        $it['currency'],
        $num($it['balance']),
        $num($it['balance_dop']),
        $it['expected'] ? date_es($it['expected']) : '',
        $isCxc ? $it['note'] : $num($it['total']),
    ]);
}
if ($mes !== null) {
    $put(['Subtotal ' . cx_month_label($mes), '', '', '', '', '', '', '', '', '', '', '', $num($sub)]);
    $put(['TOTAL', '', '', '', '', '', '', '', '', '', '', '', $num($tot['amount'])]);
} else {
    $put(['(Sin saldos pendientes)']);
}

fclose($out);
exit;
