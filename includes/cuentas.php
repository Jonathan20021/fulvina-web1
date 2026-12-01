<?php

declare(strict_types=1);

/**
 * Cuentas por cobrar (CxC) y cuentas por pagar (CxP).
 *
 * CUENTAS POR COBRAR no inventa una cartera nueva: las facturas emitidas con
 * saldo siguen saliendo de invoice_receivable_sql(), la misma fuente que la
 * cartera, el estado de cuenta y los recordatorios. Este módulo añade lo que
 * Cobros llevaba aparte en Excel:
 *   · la FECHA ESTIMADA de cobro y una nota de gestión por documento;
 *   · las cuentas que todavía NO tienen factura (el 30 % de avance de una
 *     licitación, el 40 % que resta de una cotización aprobada…), con sus
 *     abonos, para que el total por cobrar sea el de verdad.
 *
 * CUENTAS POR PAGAR es nuevo: proveedores, sus facturas, los pagos y lo que
 * queda pendiente, con el mismo cálculo de antigüedad.
 *
 * Reglas que conviene no deshacer sin pensarlo:
 *  1. LA ANTIGÜEDAD SE CUENTA DESDE LA FECHA DEL DOCUMENTO, no desde el
 *     vencimiento: es «cuánto tiempo lleva ese dinero sin entrar (o sin
 *     salir)». Lo vencido se muestra aparte. La cartera de Facturación sigue
 *     contando desde el vencimiento; por eso los dos reportes lo dicen arriba.
 *  2. EL SALDO SE RECALCULA SUMANDO los abonos que existen, nunca restando la
 *     diferencia (misma regla que includes/cobros.php).
 *  3. ANULAR UN PAGO BORRA LA FILA y deja su foto en activity_log; así ninguna
 *     suma tiene que acordarse de filtrar pagos anulados.
 *  4. Todo importe se totaliza en RD$; lo que está en USD se convierte con la
 *     tasa registrada en el documento.
 */

/* =========================================================================
   Esquema (aditivo e idempotente, como los demás ensure_*_schema)
   ========================================================================= */

function ensure_cxc_schema(): void
{
    $pdo = db(false);
    if (!$pdo || !table_exists('invoices') || !table_exists('clients')) {
        return;
    }
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS other_receivables (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            client_id INT UNSIGNED NOT NULL,
            quote_id INT UNSIGNED NULL,
            quote_pct DECIMAL(6,2) NULL,
            concept VARCHAR(190) NOT NULL,
            reference VARCHAR(80) NULL,
            doc_date DATE NOT NULL,
            due_date DATE NULL,
            expected_collection_date DATE NULL,
            collection_note VARCHAR(255) NULL,
            currency VARCHAR(3) NOT NULL DEFAULT 'DOP',
            exchange_rate DECIMAL(12,4) NOT NULL DEFAULT 1,
            amount DECIMAL(14,2) NOT NULL DEFAULT 0,
            amount_paid DECIMAL(14,2) NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'Pendiente',
            invoice_id INT UNSIGNED NULL,
            notes TEXT NULL,
            closed_at DATETIME NULL,
            close_reason VARCHAR(255) NULL,
            created_by INT UNSIGNED NULL,
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            CONSTRAINT fk_orec_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
            INDEX idx_orec_status (status),
            INDEX idx_orec_client (client_id),
            INDEX idx_orec_doc_date (doc_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS other_receivable_payments (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            receivable_id INT UNSIGNED NOT NULL,
            amount DECIMAL(14,2) NOT NULL,
            paid_at DATE NOT NULL,
            method VARCHAR(40) NULL,
            reference VARCHAR(120) NULL,
            note VARCHAR(255) NULL,
            created_by INT UNSIGNED NULL,
            created_at DATETIME NULL,
            CONSTRAINT fk_orecpay_rec FOREIGN KEY (receivable_id) REFERENCES other_receivables(id) ON DELETE CASCADE,
            INDEX idx_orecpay_paid (paid_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('ensure_cxc_schema: ' . $e->getMessage());
        return;
    }

    /* Seguimiento de cobro sobre la factura: no es dato fiscal, así que no
       pasa por el bloqueo de la factura emitida ni por el 607. */
    foreach ([
        'expected_collection_date' => 'DATE NULL DEFAULT NULL',
        'collection_note' => 'VARCHAR(255) NULL DEFAULT NULL',
    ] as $col => $def) {
        if (!column_exists('invoices', $col)) {
            try {
                $pdo->exec("ALTER TABLE invoices ADD COLUMN {$col} {$def}");
            } catch (Throwable) { /* ignore */ }
        }
    }
}

function ensure_cxp_schema(): void
{
    $pdo = db(false);
    if (!$pdo) {
        return;
    }
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS suppliers (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(190) NOT NULL,
            rnc VARCHAR(40) NULL,
            contact_name VARCHAR(160) NULL,
            email VARCHAR(190) NULL,
            phone VARCHAR(80) NULL,
            address VARCHAR(255) NULL,
            category VARCHAR(80) NULL,
            payment_terms_days SMALLINT UNSIGNED NOT NULL DEFAULT 30,
            status VARCHAR(20) NOT NULL DEFAULT 'activo',
            notes TEXT NULL,
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            INDEX idx_suppliers_name (name),
            INDEX idx_suppliers_rnc (rnc)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        /* RESTRICT a propósito: un proveedor con facturas no se borra (se
           desactiva). Borrarlo se llevaría la historia de lo que se le pagó. */
        $pdo->exec("CREATE TABLE IF NOT EXISTS payables (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            supplier_id INT UNSIGNED NOT NULL,
            doc_number VARCHAR(60) NOT NULL,
            ncf VARCHAR(19) NULL,
            concept VARCHAR(190) NULL,
            category VARCHAR(80) NULL,
            issue_date DATE NOT NULL,
            due_date DATE NULL,
            scheduled_pay_date DATE NULL,
            currency VARCHAR(3) NOT NULL DEFAULT 'DOP',
            exchange_rate DECIMAL(12,4) NOT NULL DEFAULT 1,
            total DECIMAL(14,2) NOT NULL DEFAULT 0,
            itbis_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
            itbis_retained DECIMAL(14,2) NOT NULL DEFAULT 0,
            isr_retained DECIMAL(14,2) NOT NULL DEFAULT 0,
            amount_paid DECIMAL(14,2) NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'Pendiente',
            notes TEXT NULL,
            voided_at DATETIME NULL,
            void_reason VARCHAR(255) NULL,
            created_by INT UNSIGNED NULL,
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            CONSTRAINT fk_payables_supplier FOREIGN KEY (supplier_id) REFERENCES suppliers(id),
            INDEX idx_payables_status (status),
            INDEX idx_payables_supplier (supplier_id),
            INDEX idx_payables_due (due_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS payable_payments (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            payable_id INT UNSIGNED NOT NULL,
            amount DECIMAL(14,2) NOT NULL,
            paid_at DATE NOT NULL,
            method VARCHAR(40) NULL,
            reference VARCHAR(120) NULL,
            note VARCHAR(255) NULL,
            created_by INT UNSIGNED NULL,
            created_at DATETIME NULL,
            CONSTRAINT fk_paypay_payable FOREIGN KEY (payable_id) REFERENCES payables(id) ON DELETE CASCADE,
            INDEX idx_paypay_paid (paid_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    } catch (Throwable $e) {
        error_log('ensure_cxp_schema: ' . $e->getMessage());
    }
}

function cxc_available(): bool
{
    return db(false) !== null && table_exists('other_receivables') && column_exists('invoices', 'expected_collection_date');
}

function cxp_available(): bool
{
    return db(false) !== null && table_exists('suppliers') && table_exists('payables') && table_exists('payable_payments');
}

/* =========================================================================
   Utilidades comunes
   ========================================================================= */

/** Tramos de antigüedad (días desde la fecha del documento). */
function cx_age_buckets(): array
{
    return [
        '0-30'   => '0–30 días',
        '31-60'  => '31–60 días',
        '61-90'  => '61–90 días',
        '91-120' => '91–120 días',
        '120+'   => 'Más de 120 días',
    ];
}

function cx_age_key(int $days): string
{
    return match (true) {
        $days <= 30  => '0-30',
        $days <= 60  => '31-60',
        $days <= 90  => '61-90',
        $days <= 120 => '91-120',
        default      => '120+',
    };
}

/** Tono del tramo, con el vocabulario de la cartera (ok / warn / bad). */
function cx_age_tone(string $key): string
{
    return match ($key) {
        '0-30' => 'ok',
        '31-60', '61-90' => 'warn',
        default => 'bad',
    };
}

/** Días enteros de $from a $to (hoy por defecto). Negativo si $from es futuro. */
function cx_days(string $from, ?string $to = null): int
{
    $a = strtotime($from . ' 00:00:00');
    $b = strtotime(($to ?? date('Y-m-d')) . ' 00:00:00');
    if ($a === false || $b === false) {
        return 0;
    }
    return (int) round(($b - $a) / 86400);
}

/**
 * Nombre de cliente o proveedor para una frase: los nombres se guardan casi
 * siempre en mayúsculas, y en medio de un texto se leen como un grito.
 * Las siglas conocidas (SRL, SA, INABIE…) y las partículas se respetan.
 */
function cx_nombre(string $name): string
{
    $menores = ['de', 'del', 'la', 'las', 'los', 'el', 'y', 'e', 'en', 'contra', 'para', 'por'];
    $out = [];
    foreach (preg_split('/\s+/u', trim($name)) ?: [] as $i => $w) {
        $low = mb_strtolower($w, 'UTF-8');
        if ($i > 0 && in_array($low, $menores, true)) {
            $out[] = $low;
        } elseif (in_array($w, ['SRL', 'SAS', 'SA', 'EIRL', 'INC', 'LTD', 'RD', 'INABIE', 'IDAC', 'CEDIMAT', 'CAID'], true)) {
            $out[] = $w;
        } else {
            $out[] = mb_convert_case($low, MB_CASE_TITLE, 'UTF-8');
        }
    }
    return implode(' ', $out);
}

function cx_month_label(string $ym): string
{
    $meses = [1 => 'Enero', 'Febrero', 'Marzo', 'Abril', 'Mayo', 'Junio', 'Julio', 'Agosto', 'Septiembre', 'Octubre', 'Noviembre', 'Diciembre'];
    $t = strtotime($ym . '-01');
    return $t === false ? $ym : $meses[(int) date('n', $t)] . ' ' . date('Y', $t);
}

/** Tasa para llevar a RD$ un importe en la moneda del documento. */
function cx_rate(string $currency, mixed $rate): float
{
    return strtoupper($currency) === 'USD' ? max(1.0, (float) $rate) : 1.0;
}

function cx_currency(mixed $value): string
{
    return strtoupper(trim((string) $value)) === 'USD' ? 'USD' : 'DOP';
}

/** Texto libre acotado: sin espacios sobrantes ni más largo que la columna. */
function cx_text(mixed $value, int $max): string
{
    $s = trim((string) preg_replace('/\s+/u', ' ', (string) $value));
    return mb_substr($s, 0, $max, 'UTF-8');
}

/**
 * Celda de texto para CSV: Excel ejecuta como fórmula lo que empieza por
 * = + - @ (o tabulador/retorno), y un nombre o concepto lo teclea cualquiera.
 */
function cx_csv_text(mixed $value): string
{
    $s = (string) $value;
    return ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) ? "'" . $s : $s;
}

/**
 * Totales de una lista de documentos pendientes (CxC o CxP).
 * Cada fila trae balance_dop, age, bucket, overdue_days y expected.
 */
function cx_totals(array $items): array
{
    $buckets = [];
    foreach (cx_age_buckets() as $k => $label) {
        $buckets[$k] = ['label' => $label, 'count' => 0, 'amount' => 0.0];
    }
    $out = [
        'count' => 0, 'amount' => 0.0, 'buckets' => $buckets,
        'overdue_count' => 0, 'overdue' => 0.0,
        'month_count' => 0, 'month' => 0.0,
        'week_count' => 0, 'week' => 0.0,
        'nodate_count' => 0, 'nodate' => 0.0,
        'broken_count' => 0, 'broken' => 0.0,
        'weighted_age' => 0,
    ];
    $today = date('Y-m-d');
    $monthStart = date('Y-m-01');
    $monthEnd = date('Y-m-t');
    $weekEnd = date('Y-m-d', strtotime('+7 days'));
    $ageSum = 0.0;
    foreach ($items as $it) {
        $amt = (float) $it['balance_dop'];
        $out['count']++;
        $out['amount'] += $amt;
        $out['buckets'][$it['bucket']]['count']++;
        $out['buckets'][$it['bucket']]['amount'] += $amt;
        $ageSum += $amt * max(0, (int) $it['age']);
        if ((int) $it['overdue_days'] > 0) {
            $out['overdue_count']++;
            $out['overdue'] += $amt;
        }
        $plan = $it['expected'] ?? null;
        if ($plan === null) {
            $out['nodate_count']++;
            $out['nodate'] += $amt;
        } else {
            if ($plan >= $monthStart && $plan <= $monthEnd) {
                $out['month_count']++;
                $out['month'] += $amt;
            }
            if ($plan >= $today && $plan <= $weekEnd) {
                $out['week_count']++;
                $out['week'] += $amt;
            }
            if ($plan < $today) {
                $out['broken_count']++;
                $out['broken'] += $amt;
            }
        }
    }
    $out['weighted_age'] = $out['amount'] > 0.009 ? (int) round($ageSum / $out['amount']) : 0;
    return $out;
}

/**
 * Agrupa por cliente o proveedor: [id => name, count, amount, buckets, max_age,
 * overdue, has_other]. Ordenado de mayor a menor saldo.
 */
function cx_by_party(array $items): array
{
    $rows = [];
    foreach ($items as $it) {
        $pid = (int) $it['party_id'];
        if (!isset($rows[$pid])) {
            $b = [];
            foreach (array_keys(cx_age_buckets()) as $k) {
                $b[$k] = 0.0;
            }
            $rows[$pid] = [
                'party_id' => $pid, 'name' => (string) $it['party_name'], 'rnc' => (string) ($it['party_rnc'] ?? ''),
                'count' => 0, 'amount' => 0.0, 'buckets' => $b, 'max_age' => 0,
                'overdue' => 0.0, 'has_other' => false, 'next_expected' => null,
            ];
        }
        $r = &$rows[$pid];
        $amt = (float) $it['balance_dop'];
        $r['count']++;
        $r['amount'] += $amt;
        $r['buckets'][$it['bucket']] += $amt;
        $r['max_age'] = max($r['max_age'], (int) $it['age']);
        if ((int) $it['overdue_days'] > 0) {
            $r['overdue'] += $amt;
        }
        if (($it['source'] ?? '') === 'otra') {
            $r['has_other'] = true;
        }
        $plan = $it['expected'] ?? null;
        if ($plan !== null && $plan >= date('Y-m-d') && ($r['next_expected'] === null || $plan < $r['next_expected'])) {
            $r['next_expected'] = $plan;
        }
        unset($r);
    }
    usort($rows, fn ($a, $b) => $b['amount'] <=> $a['amount'] ?: strcmp($a['name'], $b['name']));
    return $rows;
}

/** Filtros de la lista (todos opcionales, ya validados por la pantalla). */
function cx_filter(array $items, array $f): array
{
    $q = mb_strtolower(trim((string) ($f['q'] ?? '')), 'UTF-8');
    $today = date('Y-m-d');
    return array_values(array_filter($items, function (array $it) use ($f, $q, $today): bool {
        if (!empty($f['party']) && (int) $it['party_id'] !== (int) $f['party']) {
            return false;
        }
        if (!empty($f['bucket']) && $it['bucket'] !== $f['bucket']) {
            return false;
        }
        if (!empty($f['source']) && $it['source'] !== $f['source']) {
            return false;
        }
        if (!empty($f['overdue']) && (int) $it['overdue_days'] <= 0) {
            return false;
        }
        $plan = $it['expected'] ?? null;
        switch ((string) ($f['plan'] ?? '')) {
            case 'mes':
                if ($plan === null || $plan < date('Y-m-01') || $plan > date('Y-m-t')) { return false; }
                break;
            case 'semana':
                if ($plan === null || $plan < $today || $plan > date('Y-m-d', strtotime('+7 days'))) { return false; }
                break;
            case 'sin':
                if ($plan !== null) { return false; }
                break;
            case 'incumplida':
                if ($plan === null || $plan >= $today) { return false; }
                break;
        }
        if ($q !== '') {
            $hay = mb_strtolower(implode(' ', [$it['party_name'], $it['doc'], $it['ncf'] ?? '', $it['concept'] ?? '', $it['note'] ?? '', $it['party_rnc'] ?? '']), 'UTF-8');
            if (!str_contains($hay, $q)) {
                return false;
            }
        }
        return true;
    }));
}

/* =========================================================================
   CUENTAS POR COBRAR
   ========================================================================= */

/**
 * Todo lo que se está esperando cobrar: facturas emitidas con saldo (misma
 * condición que la cartera) + cuentas sin factura pendientes. Cada fila:
 * key, source (factura|otra), id, party_id, party_name, party_rnc, doc, ncf,
 * concept, doc_date, due_date, expected, note, currency, rate, total, balance,
 * balance_dop, age, overdue_days, bucket, quote_number.
 */
function cxc_items(): array
{
    if (!db(false) || !table_exists('invoices')) {
        return [];
    }
    $today = date('Y-m-d');
    $hasFollow = column_exists('invoices', 'expected_collection_date');
    $items = [];

    $rows = fetch_all(
        'SELECT invoices.*, clients.name AS c_name, clients.rnc AS c_rnc
           FROM invoices LEFT JOIN clients ON clients.id = invoices.client_id
          WHERE ' . invoice_receivable_sql() . '
          ORDER BY invoices.issue_date ASC, invoices.id ASC'
    );
    foreach ($rows as $r) {
        $balance = invoice_balance($r);
        if ($balance <= 0.009) {
            continue;
        }
        $cur = cx_currency($r['currency'] ?? 'DOP');
        $rate = cx_rate($cur, $r['exchange_rate'] ?? 1);
        $docDate = valid_date((string) ($r['issue_date'] ?? '')) ?? (valid_date(substr((string) ($r['created_at'] ?? ''), 0, 10)) ?? $today);
        $due = invoice_effective_due($r);
        $age = max(0, cx_days($docDate));
        $items[] = [
            'key' => 'f' . (int) $r['id'],
            'source' => 'factura',
            'id' => (int) $r['id'],
            'party_id' => (int) $r['client_id'],
            'party_name' => (string) (($r['c_name'] ?? '') !== '' ? $r['c_name'] : ($r['client_name'] ?: 'Cliente')),
            'party_rnc' => (string) ($r['c_rnc'] ?? $r['client_rnc'] ?? ''),
            'doc' => (string) $r['invoice_number'],
            'ncf' => (string) ($r['ncf'] ?? ''),
            'concept' => (string) ($r['title'] ?? ''),
            'doc_date' => $docDate,
            'due_date' => $due,
            'expected' => $hasFollow ? valid_date((string) ($r['expected_collection_date'] ?? '')) : null,
            'note' => $hasFollow ? (string) ($r['collection_note'] ?? '') : '',
            'currency' => $cur,
            'rate' => $rate,
            'total' => (float) $r['total'],
            'balance' => $balance,
            'balance_dop' => round($balance * $rate, 2),
            'age' => $age,
            'overdue_days' => ($due !== null && $due < $today) ? cx_days($due) : 0,
            'bucket' => cx_age_key($age),
            'quote_number' => '',
            'net' => invoice_net($r),
            'amount_paid' => (float) ($r['amount_paid'] ?? 0),
            'adjustment' => (float) ($r['balance_adjustment'] ?? 0),
        ];
    }

    if (table_exists('other_receivables')) {
        $rows = fetch_all(
            "SELECT o.*, c.name AS c_name, c.rnc AS c_rnc, q.quote_number
               FROM other_receivables o
               LEFT JOIN clients c ON c.id = o.client_id
               LEFT JOIN quotes q ON q.id = o.quote_id
              WHERE o.status = 'Pendiente' AND o.amount - o.amount_paid > 0.009
              ORDER BY o.doc_date ASC, o.id ASC"
        );
        foreach ($rows as $r) {
            $balance = round((float) $r['amount'] - (float) $r['amount_paid'], 2);
            $cur = cx_currency($r['currency'] ?? 'DOP');
            $rate = cx_rate($cur, $r['exchange_rate'] ?? 1);
            $docDate = valid_date((string) $r['doc_date']) ?? $today;
            $due = valid_date((string) ($r['due_date'] ?? ''));
            $age = max(0, cx_days($docDate));
            $items[] = [
                'key' => 'o' . (int) $r['id'],
                'source' => 'otra',
                'id' => (int) $r['id'],
                'party_id' => (int) $r['client_id'],
                'party_name' => (string) ($r['c_name'] ?? 'Cliente'),
                'party_rnc' => (string) ($r['c_rnc'] ?? ''),
                'doc' => (string) ($r['reference'] ?: 'Sin factura'),
                'ncf' => '',
                'concept' => (string) $r['concept'],
                'doc_date' => $docDate,
                'due_date' => $due,
                'expected' => valid_date((string) ($r['expected_collection_date'] ?? '')),
                'note' => (string) ($r['collection_note'] ?? ''),
                'currency' => $cur,
                'rate' => $rate,
                'total' => (float) $r['amount'],
                'balance' => $balance,
                'balance_dop' => round($balance * $rate, 2),
                'age' => $age,
                'overdue_days' => ($due !== null && $due < $today) ? cx_days($due) : 0,
                'bucket' => cx_age_key($age),
                'quote_number' => (string) ($r['quote_number'] ?? ''),
                'quote_pct' => $r['quote_pct'] !== null ? (float) $r['quote_pct'] : null,
                'amount_paid' => (float) $r['amount_paid'],
                'raw' => $r,
            ];
        }
    }

    usort($items, fn ($a, $b) => strcmp($a['doc_date'], $b['doc_date']) ?: strcmp($a['key'], $b['key']));
    return $items;
}

/** Fecha estimada y nota de gestión de una factura o de una cuenta sin factura. */
function cxc_save_followup(string $source, int $id, ?string $expected, string $note): array
{
    if (!cxc_available() || $id <= 0) {
        return [false, 'El módulo de cuentas por cobrar no está disponible.'];
    }
    $note = cx_text($note, 255);
    if ($source === 'factura') {
        $st = db()->prepare("UPDATE invoices SET expected_collection_date = ?, collection_note = ? WHERE id = ? AND status = 'Emitida'");
        $st->execute([$expected, $note !== '' ? $note : null, $id]);
        if ($st->rowCount() === 0 && !fetch_one("SELECT id FROM invoices WHERE id = ? AND status = 'Emitida'", [$id])) {
            return [false, 'La factura ya no está pendiente de cobro.'];
        }
        log_activity('invoice', $id, 'cobro_seguimiento', ($expected ? 'Cobro estimado: ' . date_es($expected) : 'Sin fecha estimada') . ($note !== '' ? ' · ' . $note : ''));
        return [true, 'Seguimiento guardado.'];
    }
    if ($source === 'otra') {
        $st = db()->prepare("UPDATE other_receivables SET expected_collection_date = ?, collection_note = ?, updated_at = NOW() WHERE id = ? AND status = 'Pendiente'");
        $st->execute([$expected, $note !== '' ? $note : null, $id]);
        if ($st->rowCount() === 0 && !fetch_one("SELECT id FROM other_receivables WHERE id = ? AND status = 'Pendiente'", [$id])) {
            return [false, 'Esa cuenta ya no está pendiente.'];
        }
        log_activity('other_receivable', $id, 'cobro_seguimiento', ($expected ? 'Cobro estimado: ' . date_es($expected) : 'Sin fecha estimada') . ($note !== '' ? ' · ' . $note : ''));
        return [true, 'Seguimiento guardado.'];
    }
    return [false, 'Documento no reconocido.'];
}

/**
 * Corrige lo que el cliente debe de UNA factura, desde Cuentas por cobrar.
 *
 * Pedido de Delgis (2026-12-01): «esas facturas no las adeudan completas […]
 * casi siempre dan avances». Igual que al corregir un recibo, el cambio se
 * guarda como lo que es, nunca como un número suelto:
 *   · modo 'abono'  → el cliente adelantó dinero que no estaba registrado: se
 *     registra como un cobro de verdad, con fecha, forma de pago y su propio
 *     recibo (entra en cobros, estado de cuenta, reportes y 607);
 *   · modo 'ajuste' → se le rebaja sin cobrar (descuento, redondeo,
 *     incobrable): ajuste de cartera, que no toca el comprobante fiscal.
 * Subir el saldo solo deshace un ajuste de cartera anterior; un abono mal
 * registrado se corrige anulando su recibo en Facturación.
 *
 * $in = ['real' (lo que debe de verdad), 'modo', 'fecha', 'metodo', 'referencia', 'motivo']
 * Devuelve [ok, mensaje].
 */
function cxc_invoice_adjust(int $invoiceId, array $in): array
{
    if ($invoiceId <= 0 || !function_exists('invoice_recalc_paid')) {
        return [false, 'Factura no reconocida.'];
    }
    if (trim((string) ($in['real'] ?? '')) === '') {
        return [false, 'Escribe cuánto debe de verdad hoy.'];
    }
    $real = round(amount_parse($in['real']), 2);
    $modo = ($in['modo'] ?? '') === 'ajuste' ? 'ajuste' : 'abono';
    $fecha = valid_date((string) ($in['fecha'] ?? ''));
    $metodo = cx_text($in['metodo'] ?? '', 40);
    $ref = cx_text($in['referencia'] ?? '', 120);
    $motivo = cx_text($in['motivo'] ?? '', 200);
    if ($real < 0) {
        return [false, 'Lo que debe no puede ser negativo.'];
    }

    try {
        return cobros_con_reintento(function () use ($invoiceId, $real, $modo, $fecha, $metodo, $ref, $motivo): array {
            $pdo = db();
            $pdo->beginTransaction();
            try {
                // La primera lectura bloquea: así la transacción no trabaja con
                // una foto anterior a otro cobro que entró mientras tanto.
                $inv = $pdo->query('SELECT * FROM invoices WHERE id=' . $invoiceId . ' FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
                $doc = $inv ? (string) ($inv['ncf'] ?: $inv['invoice_number']) : '';
                $fail = function (string $m) use ($pdo): array { $pdo->rollBack(); return [false, $m]; };
                if (!$inv || (string) $inv['status'] !== 'Emitida' || !empty($inv['is_proforma']) || invoice_is_credit_note($inv)) {
                    return $fail('Esa factura ya no está pendiente de cobro.');
                }
                $cur = cx_currency($inv['currency'] ?? 'DOP');
                $saldo = invoice_balance($inv);
                if (abs($real - $saldo) < 0.005) {
                    return $fail('El saldo de ' . $doc . ' ya es ' . money_cur($saldo, $cur) . ': no hay nada que cambiar.');
                }
                $ajusteActual = round((float) ($inv['balance_adjustment'] ?? 0), 2);
                $user = current_user() ?? [];

                /* ---- Sube: solo deshacer un ajuste de cartera ---------------- */
                if ($real > $saldo) {
                    $sube = round($real - $saldo, 2);
                    if (!balance_adjustment_available() || $sube > $ajusteActual + 0.009) {
                        return $fail(sprintf(
                            'Para que %s deba más de %s hay que anular o corregir sus recibos en Facturación%s.',
                            $doc, money_cur($saldo, $cur),
                            $ajusteActual > 0.009 ? '; aquí solo se puede deshacer su ajuste de cartera (' . money_cur($ajusteActual, $cur) . ')' : ''
                        ));
                    }
                    if ($motivo === '') {
                        return $fail('Escribe por qué vuelve a subir el saldo.');
                    }
                    $nuevo = round($ajusteActual - $sube, 2);
                    $pdo->prepare('UPDATE invoices SET balance_adjustment = ?, updated_at = NOW() WHERE id = ?')->execute([$nuevo, $invoiceId]);
                    invoice_recalc_paid($pdo, $invoiceId);
                    $pdo->commit();
                    log_activity('invoice', $invoiceId, 'cartera_ajuste', sprintf('%s: ajuste de cartera %s → %s (saldo %s → %s) · %s', $doc, money_cur($ajusteActual, $cur), money_cur($nuevo, $cur), money_cur($saldo, $cur), money_cur($real, $cur), $motivo));
                    return [true, sprintf('Se deshizo parte del ajuste de %s: ahora debe %s.', $doc, money_cur($real, $cur))];
                }

                $baja = round($saldo - $real, 2);

                /* ---- Baja por un avance que no estaba registrado ------------- */
                if ($modo === 'abono') {
                    if ($fecha === null) {
                        return $fail('Indica la fecha en que el cliente dio el avance.');
                    }
                    if ($fecha > date('Y-m-d')) {
                        return $fail('La fecha del avance no puede ser futura.');
                    }
                    $nota = mb_substr('Avance registrado desde Cuentas por cobrar' . ($motivo !== '' ? ' · ' . $motivo : ''), 0, 255);
                    $numero = '';
                    if (column_exists('invoice_payments', 'receipt_number')) {
                        $numero = reserve_receipt_number($pdo);
                        $pdo->prepare('INSERT INTO invoice_payments (receipt_number, invoice_id, amount, method, reference, paid_at, note, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())')
                            ->execute([$numero, $invoiceId, $baja, $metodo ?: null, $ref ?: null, $fecha, $nota, ($user['id'] ?? 0) ?: null]);
                    } else {
                        $pdo->prepare('INSERT INTO invoice_payments (invoice_id, amount, method, reference, paid_at, note, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())')
                            ->execute([$invoiceId, $baja, $metodo ?: null, $ref ?: null, $fecha, $nota, ($user['id'] ?? 0) ?: null]);
                    }
                    invoice_recalc_paid($pdo, $invoiceId);
                    $pdo->commit();
                    log_activity('invoice', $invoiceId, 'cobro_registrado', sprintf('%s: avance de %s del %s%s, registrado desde Cuentas por cobrar (saldo %s → %s)', $doc, money_cur($baja, $cur), date_es($fecha), $numero !== '' ? ' · ' . $numero : '', money_cur($saldo, $cur), money_cur($real, $cur)));
                    return [true, sprintf('Avance de %s registrado en %s%s. Ahora debe %s.', money_cur($baja, $cur), $doc, $numero !== '' ? ' con el recibo ' . $numero : '', money_cur($real, $cur))];
                }

                /* ---- Baja sin cobro: ajuste de cartera ----------------------- */
                if (!balance_adjustment_available()) {
                    return $fail('El ajuste de cartera no está disponible en esta base.');
                }
                if ($motivo === '') {
                    return $fail('Escribe el motivo de la rebaja (descuento, redondeo, incobrable…).');
                }
                $nuevo = round($ajusteActual + $baja, 2);
                $pdo->prepare('UPDATE invoices SET balance_adjustment = ?, updated_at = NOW() WHERE id = ?')->execute([$nuevo, $invoiceId]);
                invoice_recalc_paid($pdo, $invoiceId);
                $pdo->commit();
                log_activity('invoice', $invoiceId, 'cartera_ajuste', sprintf('%s: ajuste de cartera %s → %s (saldo %s → %s) · %s', $doc, money_cur($ajusteActual, $cur), money_cur($nuevo, $cur), money_cur($saldo, $cur), money_cur($real, $cur), $motivo));
                return [true, sprintf('Rebaja de %s aplicada a %s sin cobro. Ahora debe %s.', money_cur($baja, $cur), $doc, money_cur($real, $cur))];
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                throw $e;
            }
        });
    } catch (Throwable $e) {
        error_log('cxc_invoice_adjust: ' . $e->getMessage());
        return [false, 'No se pudo guardar el cambio. Inténtalo de nuevo.'];
    }
}

/** Cotizaciones aprobadas por cliente, para enlazar una cuenta sin factura. */
function cxc_quote_options(): array
{
    if (!db(false) || !table_exists('quotes')) {
        return [];
    }
    $out = [];
    foreach (fetch_all("SELECT id, client_id, quote_number, title, total, currency FROM quotes WHERE status = 'Aprobado' ORDER BY id DESC") as $q) {
        $out[(int) $q['client_id']][] = [
            'id' => (int) $q['id'],
            'label' => $q['quote_number'] . ($q['title'] ? ' · ' . mb_substr((string) $q['title'], 0, 60) : ''),
            'total' => (float) $q['total'],
            'currency' => cx_currency($q['currency'] ?? 'DOP'),
        ];
    }
    return $out;
}

/**
 * Crea o corrige una cuenta por cobrar sin factura. Devuelve [ok, mensaje, id].
 * Solo se corrige mientras está Pendiente, y nunca por debajo de lo abonado.
 */
function other_receivable_save(array $in, int $id = 0): array
{
    if (!cxc_available()) {
        return [false, 'El módulo de cuentas por cobrar no está disponible.', 0];
    }
    $clientId = (int) ($in['client_id'] ?? 0);
    $concept = cx_text($in['concept'] ?? '', 190);
    $reference = cx_text($in['reference'] ?? '', 80);
    $docDate = valid_date((string) ($in['doc_date'] ?? ''));
    $due = valid_date((string) ($in['due_date'] ?? ''));
    $expected = valid_date((string) ($in['expected_collection_date'] ?? ''));
    $note = cx_text($in['collection_note'] ?? '', 255);
    $notes = trim(mb_substr((string) ($in['notes'] ?? ''), 0, 2000, 'UTF-8'));
    $currency = cx_currency($in['currency'] ?? 'DOP');
    $rate = $currency === 'USD' ? amount_parse($in['exchange_rate'] ?? 0) : 1.0;
    $amount = round(amount_parse($in['amount'] ?? 0), 2);
    $quoteId = (int) ($in['quote_id'] ?? 0);
    $pct = trim((string) ($in['quote_pct'] ?? '')) === '' ? null : round(amount_parse($in['quote_pct']), 2);

    if (!fetch_one('SELECT id FROM clients WHERE id = ?', [$clientId])) {
        return [false, 'Elige el cliente.', 0];
    }
    if ($concept === '') {
        return [false, 'Escribe el concepto: qué se está cobrando (ej. «Avance 30 % licitación»).', 0];
    }
    if ($docDate === null) {
        return [false, 'La fecha del documento no es válida.', 0];
    }
    if ($due !== null && $due < $docDate) {
        return [false, 'El vencimiento no puede ser anterior a la fecha del documento.', 0];
    }
    if ($amount <= 0) {
        return [false, 'El monto debe ser mayor que cero.', 0];
    }
    if ($amount > 9999999999.99) {
        return [false, 'El monto es demasiado grande.', 0];
    }
    if ($currency === 'USD' && ($rate < 1 || $rate > 1000)) {
        return [false, 'Indica la tasa del dólar para llevar el monto a pesos.', 0];
    }
    if ($quoteId > 0) {
        $q = fetch_one('SELECT id FROM quotes WHERE id = ? AND client_id = ?', [$quoteId, $clientId]);
        if (!$q) {
            return [false, 'La cotización elegida no es de ese cliente.', 0];
        }
    } else {
        $quoteId = 0;
    }
    if ($pct !== null && ($pct <= 0 || $pct > 100)) {
        return [false, 'El porcentaje debe estar entre 0 y 100.', 0];
    }

    $pdo = db();
    if ($id > 0) {
        $pdo->beginTransaction();
        try {
            $cur = fetch_one('SELECT * FROM other_receivables WHERE id = ? FOR UPDATE', [$id]);
            if (!$cur) {
                $pdo->rollBack();
                return [false, 'La cuenta no existe.', 0];
            }
            if ($cur['status'] !== 'Pendiente') {
                $pdo->rollBack();
                return [false, 'Solo se corrige una cuenta pendiente. Reábrela primero si hace falta.', 0];
            }
            if ($amount + 0.009 < (float) $cur['amount_paid']) {
                $pdo->rollBack();
                return [false, 'El monto no puede quedar por debajo de lo ya abonado (' . money_cur($cur['amount_paid'], $cur['currency']) . ').', 0];
            }
            if ((float) $cur['amount_paid'] > 0.009 && $currency !== $cur['currency']) {
                $pdo->rollBack();
                return [false, 'Tiene abonos registrados: la moneda ya no se puede cambiar.', 0];
            }
            $pdo->prepare('UPDATE other_receivables SET client_id=?, quote_id=?, quote_pct=?, concept=?, reference=?, doc_date=?, due_date=?, expected_collection_date=?, collection_note=?, currency=?, exchange_rate=?, amount=?, notes=?, updated_at=NOW() WHERE id=?')
                ->execute([$clientId, $quoteId ?: null, $pct, $concept, $reference ?: null, $docDate, $due, $expected, $note ?: null, $currency, $rate, $amount, $notes ?: null, $id]);
            other_receivable_recalc($pdo, $id);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            error_log('other_receivable_save: ' . $e->getMessage());
            return [false, 'No se pudo guardar la cuenta.', 0];
        }
        log_activity('other_receivable', $id, 'cxc_actualizada', $concept . ' · ' . money_cur($amount, $currency));
        return [true, 'Cuenta por cobrar actualizada.', $id];
    }

    try {
        $pdo->prepare('INSERT INTO other_receivables (client_id, quote_id, quote_pct, concept, reference, doc_date, due_date, expected_collection_date, collection_note, currency, exchange_rate, amount, amount_paid, status, notes, created_by, created_at, updated_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,0,\'Pendiente\',?,?,NOW(),NOW())')
            ->execute([$clientId, $quoteId ?: null, $pct, $concept, $reference ?: null, $docDate, $due, $expected, $note ?: null, $currency, $rate, $amount, $notes ?: null, current_user()['id'] ?? null]);
        $newId = (int) $pdo->lastInsertId();
    } catch (Throwable $e) {
        error_log('other_receivable_save: ' . $e->getMessage());
        return [false, 'No se pudo guardar la cuenta.', 0];
    }
    log_activity('other_receivable', $newId, 'cxc_creada', $concept . ' · ' . money_cur($amount, $currency));
    return [true, 'Cuenta por cobrar registrada.', $newId];
}

/** Valores del formulario para corregir una cuenta sin factura. */
function cx_other_form(array $o): array
{
    $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
    return [
        'id' => (int) $o['id'],
        'client_id' => (string) (int) $o['client_id'],
        'quote_id' => !empty($o['quote_id']) ? (string) (int) $o['quote_id'] : '',
        'quote_pct' => $o['quote_pct'] !== null ? $num($o['quote_pct']) : '',
        'concept' => (string) $o['concept'],
        'reference' => (string) ($o['reference'] ?? ''),
        'doc_date' => valid_date((string) $o['doc_date']) ?? '',
        'due_date' => valid_date((string) ($o['due_date'] ?? '')) ?? '',
        'currency' => cx_currency($o['currency'] ?? 'DOP'),
        'exchange_rate' => cx_currency($o['currency'] ?? 'DOP') === 'USD' ? $num($o['exchange_rate']) : '',
        'amount' => number_format((float) $o['amount'], 2, '.', ''),
        'expected_collection_date' => valid_date((string) ($o['expected_collection_date'] ?? '')) ?? '',
        'collection_note' => (string) ($o['collection_note'] ?? ''),
        'notes' => (string) ($o['notes'] ?? ''),
    ];
}

/**
 * Recalcula lo abonado sumando y ajusta el estado. Dentro de una transacción.
 * Las dos lecturas BLOQUEAN (FOR UPDATE): una lectura normal usaría la foto
 * que InnoDB tomó al principio de la transacción y podría no ver un abono que
 * otra persona confirmó mientras esperábamos el bloqueo.
 */
function other_receivable_recalc(PDO $pdo, int $id): void
{
    $row = $pdo->prepare('SELECT amount, status FROM other_receivables WHERE id = ? FOR UPDATE');
    $row->execute([$id]);
    $r = $row->fetch();
    if (!$r) {
        return;
    }
    $st = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM other_receivable_payments WHERE receivable_id = ? FOR UPDATE');
    $st->execute([$id]);
    $paid = round((float) $st->fetchColumn(), 2);
    $status = (string) $r['status'];
    $settled = (float) $r['amount'] - $paid <= 0.009;
    if ($status === 'Pendiente' && $settled) {
        $pdo->prepare("UPDATE other_receivables SET amount_paid = ?, status = 'Cobrada', closed_at = NOW(), updated_at = NOW() WHERE id = ?")->execute([$paid, $id]);
    } elseif ($status === 'Cobrada' && !$settled) {
        $pdo->prepare("UPDATE other_receivables SET amount_paid = ?, status = 'Pendiente', closed_at = NULL, updated_at = NOW() WHERE id = ?")->execute([$paid, $id]);
    } else {
        $pdo->prepare('UPDATE other_receivables SET amount_paid = ?, updated_at = NOW() WHERE id = ?')->execute([$paid, $id]);
    }
}

/** Registra un abono a una cuenta sin factura. Devuelve [ok, mensaje]. */
function other_receivable_pay(int $id, array $in): array
{
    if (!cxc_available()) {
        return [false, 'El módulo de cuentas por cobrar no está disponible.'];
    }
    $amount = round(amount_parse($in['amount'] ?? 0), 2);
    $paidAt = valid_date((string) ($in['paid_at'] ?? '')) ?? date('Y-m-d');
    $method = cx_text($in['method'] ?? '', 40);
    $ref = cx_text($in['reference'] ?? '', 120);
    $note = cx_text($in['note'] ?? '', 255);
    if ($amount <= 0) {
        return [false, 'El abono debe ser mayor que cero.'];
    }
    if ($paidAt > date('Y-m-d')) {
        return [false, 'La fecha del abono no puede ser futura.'];
    }
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $r = fetch_one('SELECT * FROM other_receivables WHERE id = ? FOR UPDATE', [$id]);
        if (!$r || $r['status'] !== 'Pendiente') {
            $pdo->rollBack();
            return [false, 'Esa cuenta ya no está pendiente.'];
        }
        $balance = round((float) $r['amount'] - (float) $r['amount_paid'], 2);
        if ($amount > $balance + 0.009) {
            $pdo->rollBack();
            return [false, 'El abono (' . money_cur($amount, $r['currency']) . ') es mayor que el saldo (' . money_cur($balance, $r['currency']) . ').'];
        }
        $pdo->prepare('INSERT INTO other_receivable_payments (receivable_id, amount, paid_at, method, reference, note, created_by, created_at) VALUES (?,?,?,?,?,?,?,NOW())')
            ->execute([$id, $amount, $paidAt, $method ?: null, $ref ?: null, $note ?: null, current_user()['id'] ?? null]);
        other_receivable_recalc($pdo, $id);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('other_receivable_pay: ' . $e->getMessage());
        return [false, 'No se pudo registrar el abono.'];
    }
    log_activity('other_receivable', $id, 'cxc_abono', money_cur($amount, $r['currency']) . ' · ' . date_es($paidAt) . ($method ? ' · ' . $method : '') . ($ref ? ' · ' . $ref : ''));
    return [true, 'Abono registrado: ' . money_cur($amount, $r['currency']) . '.'];
}

/** Anula un abono: borra la fila, guarda su foto en el historial y recalcula. */
function other_receivable_payment_void(int $paymentId, string $reason): array
{
    $reason = cx_text($reason, 255);
    if ($reason === '') {
        return [false, 'Escribe el motivo de la anulación.'];
    }
    $pdo = db();
    /* Se localiza la cuenta FUERA de la transacción: la primera lectura dentro
       tiene que ser la que bloquea, o la transacción trabajaría con una foto
       anterior al bloqueo. */
    $p = fetch_one('SELECT receivable_id FROM other_receivable_payments WHERE id = ?', [$paymentId]);
    if (!$p) {
        return [false, 'Ese abono ya no existe.'];
    }
    try {
        $pdo->beginTransaction();
        $r = fetch_one('SELECT * FROM other_receivables WHERE id = ? FOR UPDATE', [(int) $p['receivable_id']]);
        $p = fetch_one('SELECT * FROM other_receivable_payments WHERE id = ? FOR UPDATE', [$paymentId]);
        if (!$r || !$p) {
            $pdo->rollBack();
            return [false, 'Ese abono ya no existe.'];
        }
        if (!in_array($r['status'], ['Pendiente', 'Cobrada'], true)) {
            $pdo->rollBack();
            return [false, 'La cuenta está ' . mb_strtolower((string) $r['status']) . ': reábrela antes de tocar sus abonos.'];
        }
        $pdo->prepare('DELETE FROM other_receivable_payments WHERE id = ?')->execute([$paymentId]);
        other_receivable_recalc($pdo, (int) $r['id']);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('other_receivable_payment_void: ' . $e->getMessage());
        return [false, 'No se pudo anular el abono.'];
    }
    log_activity('other_receivable', (int) $r['id'], 'cxc_abono_anulado', 'Motivo: ' . $reason . ' · ' . json_encode($p, JSON_UNESCAPED_UNICODE));
    return [true, 'Abono anulado; el saldo volvió a la cuenta.'];
}

/**
 * Cierra una cuenta sin factura sin cobrarla: «Anulada» (ya no se cobrará) o
 * «Facturada» (se emitió su factura en el CRM y el saldo sigue en ella).
 */
function other_receivable_close(int $id, string $as, string $reason, int $invoiceId = 0): array
{
    $reason = cx_text($reason, 255);
    if (!in_array($as, ['Anulada', 'Facturada'], true)) {
        return [false, 'Acción no válida.'];
    }
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $r = fetch_one('SELECT * FROM other_receivables WHERE id = ? FOR UPDATE', [$id]);
        if (!$r || $r['status'] !== 'Pendiente') {
            $pdo->rollBack();
            return [false, 'Esa cuenta ya no está pendiente.'];
        }
        if ($as === 'Anulada' && $reason === '') {
            $pdo->rollBack();
            return [false, 'Escribe por qué ya no se cobrará.'];
        }
        if ($as === 'Facturada' && (float) $r['amount_paid'] > 0.009) {
            $pdo->rollBack();
            return [false, 'Tiene abonos registrados (' . money_cur($r['amount_paid'], $r['currency']) . '). Regístralos como cobro de la factura y anúlalos aquí antes de marcarla como facturada; si no, ese dinero no constaría en ningún saldo.'];
        }
        if ($as === 'Facturada') {
            $inv = fetch_one("SELECT id, invoice_number FROM invoices WHERE id = ? AND client_id = ? AND status IN ('Emitida','Pagada')", [$invoiceId, (int) $r['client_id']]);
            if (!$inv) {
                $pdo->rollBack();
                return [false, 'Elige la factura emitida de ese cliente que la sustituye.'];
            }
            $reason = 'Facturada en ' . $inv['invoice_number'] . ($reason !== '' ? ' · ' . $reason : '');
        }
        $pdo->prepare('UPDATE other_receivables SET status = ?, invoice_id = ?, close_reason = ?, closed_at = NOW(), updated_at = NOW() WHERE id = ?')
            ->execute([$as, $as === 'Facturada' ? $invoiceId : null, $reason, $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('other_receivable_close: ' . $e->getMessage());
        return [false, 'No se pudo cerrar la cuenta.'];
    }
    log_activity('other_receivable', $id, $as === 'Anulada' ? 'cxc_anulada' : 'cxc_facturada', $reason);
    return [true, $as === 'Anulada' ? 'Cuenta anulada: ya no suma en lo pendiente.' : 'Cuenta marcada como facturada: su saldo lo lleva ahora la factura.'];
}

/** Devuelve a Pendiente una cuenta anulada o marcada como facturada. */
function other_receivable_reopen(int $id): array
{
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $r = fetch_one('SELECT * FROM other_receivables WHERE id = ? FOR UPDATE', [$id]);
        if (!$r || !in_array($r['status'], ['Anulada', 'Facturada'], true)) {
            $pdo->rollBack();
            return [false, 'Solo se reabre una cuenta anulada o facturada.'];
        }
        $pdo->prepare("UPDATE other_receivables SET status = 'Pendiente', invoice_id = NULL, close_reason = NULL, closed_at = NULL, updated_at = NOW() WHERE id = ?")->execute([$id]);
        other_receivable_recalc($pdo, $id);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('other_receivable_reopen: ' . $e->getMessage());
        return [false, 'No se pudo reabrir.'];
    }
    log_activity('other_receivable', $id, 'cxc_reabierta', (string) $r['status'] . ' → Pendiente');
    return [true, 'Cuenta reabierta.'];
}

/* =========================================================================
   CUENTAS POR PAGAR
   ========================================================================= */

function cxp_categories(): array
{
    return ['Compra de equipos', 'Repuestos y materiales', 'Gases medicinales', 'Servicios profesionales', 'Alquiler', 'Transporte y fletes', 'Importación y aduanas', 'Servicios básicos', 'Impuestos', 'Otros'];
}

function cxp_payment_methods(): array
{
    return ['Transferencia', 'Cheque', 'Efectivo', 'Tarjeta de crédito', 'Depósito', 'Otro'];
}

/** Neto que de verdad se le paga al proveedor: total menos lo que le retenemos. */
function payable_net(array $p): float
{
    return round((float) $p['total'] - (float) ($p['itbis_retained'] ?? 0) - (float) ($p['isr_retained'] ?? 0), 2);
}

function payable_balance(array $p): float
{
    return round(payable_net($p) - (float) ($p['amount_paid'] ?? 0), 2);
}

/** Proveedor nuevo o corregido. Devuelve [ok, mensaje, id]. */
function supplier_save(array $in, int $id = 0): array
{
    if (!cxp_available()) {
        return [false, 'El módulo de cuentas por pagar no está disponible.', 0];
    }
    $name = cx_text($in['name'] ?? '', 190);
    $rnc = cx_text($in['rnc'] ?? '', 40);
    $email = cx_text($in['email'] ?? '', 190);
    $terms = (int) ($in['payment_terms_days'] ?? 30);
    $status = ($in['status'] ?? 'activo') === 'inactivo' ? 'inactivo' : 'activo';
    if ($name === '') {
        return [false, 'El nombre del proveedor es obligatorio.', 0];
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return [false, 'El correo no es válido.', 0];
    }
    if ($terms < 0 || $terms > 365) {
        return [false, 'El plazo de pago va de 0 a 365 días.', 0];
    }
    $dup = fetch_one(
        'SELECT id, name FROM suppliers WHERE id <> ? AND (LOWER(name) = LOWER(?) OR (? <> \'\' AND REPLACE(rnc, \'-\', \'\') = REPLACE(?, \'-\', \'\')))',
        [$id, $name, $rnc, $rnc]
    );
    if ($dup) {
        return [false, 'Ya existe el proveedor «' . $dup['name'] . '» con ese nombre o RNC.', 0];
    }
    $vals = [
        $name, $rnc ?: null, cx_text($in['contact_name'] ?? '', 160) ?: null, $email ?: null,
        cx_text($in['phone'] ?? '', 80) ?: null, cx_text($in['address'] ?? '', 255) ?: null,
        cx_text($in['category'] ?? '', 80) ?: null, $terms, $status,
        trim(mb_substr((string) ($in['notes'] ?? ''), 0, 2000, 'UTF-8')) ?: null,
    ];
    try {
        if ($id > 0) {
            $st = db()->prepare('UPDATE suppliers SET name=?, rnc=?, contact_name=?, email=?, phone=?, address=?, category=?, payment_terms_days=?, status=?, notes=?, updated_at=NOW() WHERE id=?');
            $st->execute([...$vals, $id]);
            log_activity('supplier', $id, 'proveedor_actualizado', $name);
            return [true, 'Proveedor actualizado.', $id];
        }
        db()->prepare('INSERT INTO suppliers (name, rnc, contact_name, email, phone, address, category, payment_terms_days, status, notes, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,NOW(),NOW())')->execute($vals);
        $newId = (int) db()->lastInsertId();
        log_activity('supplier', $newId, 'proveedor_creado', $name);
        return [true, 'Proveedor registrado.', $newId];
    } catch (Throwable $e) {
        error_log('supplier_save: ' . $e->getMessage());
        return [false, 'No se pudo guardar el proveedor.', 0];
    }
}

function supplier_delete(int $id): array
{
    if (db_count('payables', 'supplier_id = ?', [$id]) > 0) {
        return [false, 'Tiene facturas registradas: desactívalo en lugar de borrarlo, así se conserva lo que se le pagó.'];
    }
    $s = fetch_one('SELECT name FROM suppliers WHERE id = ?', [$id]);
    if (!$s) {
        return [false, 'El proveedor no existe.'];
    }
    try {
        db()->prepare('DELETE FROM suppliers WHERE id = ?')->execute([$id]);
    } catch (Throwable) {
        return [false, 'No se pudo eliminar el proveedor.'];
    }
    log_activity('supplier', $id, 'proveedor_eliminado', (string) $s['name']);
    return [true, 'Proveedor eliminado.'];
}

/** Factura de proveedor nueva o corregida. Devuelve [ok, mensaje, id]. */
function payable_save(array $in, int $id = 0): array
{
    if (!cxp_available()) {
        return [false, 'El módulo de cuentas por pagar no está disponible.', 0];
    }
    $supplierId = (int) ($in['supplier_id'] ?? 0);
    $supplier = fetch_one('SELECT * FROM suppliers WHERE id = ?', [$supplierId]);
    $docNumber = cx_text($in['doc_number'] ?? '', 60);
    $ncf = strtoupper(cx_text(str_replace([' ', '-'], '', (string) ($in['ncf'] ?? '')), 19));
    $issue = valid_date((string) ($in['issue_date'] ?? ''));
    $due = valid_date((string) ($in['due_date'] ?? ''));
    $sched = valid_date((string) ($in['scheduled_pay_date'] ?? ''));
    $currency = cx_currency($in['currency'] ?? 'DOP');
    $rate = $currency === 'USD' ? amount_parse($in['exchange_rate'] ?? 0) : 1.0;
    $total = round(amount_parse($in['total'] ?? 0), 2);
    $itbis = round(amount_parse($in['itbis_amount'] ?? 0), 2);
    $retItbis = round(amount_parse($in['itbis_retained'] ?? 0), 2);
    $retIsr = round(amount_parse($in['isr_retained'] ?? 0), 2);
    $category = cx_text($in['category'] ?? '', 80);

    if (!$supplier) {
        return [false, 'Elige el proveedor.', 0];
    }
    if ($docNumber === '' && $ncf === '') {
        return [false, 'Escribe el número de factura del proveedor o su NCF.', 0];
    }
    if ($docNumber === '') {
        $docNumber = $ncf;
    }
    if ($ncf !== '' && !preg_match('/^(B[0-9]{10}|E[0-9]{12})$/', $ncf)) {
        return [false, 'El NCF no tiene el formato de la DGII (B0100000001 o E310000000001).', 0];
    }
    if ($issue === null) {
        return [false, 'La fecha de la factura no es válida.', 0];
    }
    if ($due === null) {
        $due = date('Y-m-d', strtotime($issue . ' +' . (int) $supplier['payment_terms_days'] . ' days'));
    }
    if ($due < $issue) {
        return [false, 'El vencimiento no puede ser anterior a la fecha de la factura.', 0];
    }
    if ($total <= 0 || $total > 9999999999.99) {
        return [false, 'El total debe ser mayor que cero.', 0];
    }
    if ($itbis < 0 || $itbis > $total) {
        return [false, 'El ITBIS facturado no puede superar el total.', 0];
    }
    if ($retItbis < 0 || $retIsr < 0 || $retItbis + $retIsr >= $total) {
        return [false, 'Las retenciones no pueden igualar ni superar el total.', 0];
    }
    if ($currency === 'USD' && ($rate < 1 || $rate > 1000)) {
        return [false, 'Indica la tasa del dólar para llevar el monto a pesos.', 0];
    }
    /* Registrar dos veces la misma factura es pagarla dos veces. */
    $dup = fetch_one(
        "SELECT id, doc_number FROM payables WHERE supplier_id = ? AND id <> ? AND status <> 'Anulada' AND (doc_number = ? OR (? <> '' AND ncf = ?))",
        [$supplierId, $id, $docNumber, $ncf, $ncf]
    );
    if ($dup) {
        return [false, 'Esa factura ya está registrada para este proveedor (' . $dup['doc_number'] . ').', 0];
    }

    $net = round($total - $retItbis - $retIsr, 2);
    $vals = [$supplierId, $docNumber, $ncf ?: null, cx_text($in['concept'] ?? '', 190) ?: null, $category ?: null, $issue, $due, $sched, $currency, $rate, $total, $itbis, $retItbis, $retIsr, trim(mb_substr((string) ($in['notes'] ?? ''), 0, 2000, 'UTF-8')) ?: null];
    $pdo = db();
    try {
        $pdo->beginTransaction();
        if ($id > 0) {
            $cur = fetch_one('SELECT * FROM payables WHERE id = ? FOR UPDATE', [$id]);
            if (!$cur || $cur['status'] === 'Anulada') {
                $pdo->rollBack();
                return [false, 'Esa factura no se puede corregir.', 0];
            }
            if ($net + 0.009 < (float) $cur['amount_paid']) {
                $pdo->rollBack();
                return [false, 'El neto a pagar no puede quedar por debajo de lo ya pagado (' . money_cur($cur['amount_paid'], $cur['currency']) . ').', 0];
            }
            if ((float) $cur['amount_paid'] > 0.009 && $currency !== $cur['currency']) {
                $pdo->rollBack();
                return [false, 'Tiene pagos registrados: la moneda ya no se puede cambiar.', 0];
            }
            $pdo->prepare('UPDATE payables SET supplier_id=?, doc_number=?, ncf=?, concept=?, category=?, issue_date=?, due_date=?, scheduled_pay_date=?, currency=?, exchange_rate=?, total=?, itbis_amount=?, itbis_retained=?, isr_retained=?, notes=?, updated_at=NOW() WHERE id=?')
                ->execute([...$vals, $id]);
            payable_recalc($pdo, $id);
            $pdo->commit();
            log_activity('payable', $id, 'cxp_actualizada', $supplier['name'] . ' · ' . $docNumber . ' · ' . money_cur($total, $currency));
            return [true, 'Factura de proveedor actualizada.', $id];
        }
        $pdo->prepare('INSERT INTO payables (supplier_id, doc_number, ncf, concept, category, issue_date, due_date, scheduled_pay_date, currency, exchange_rate, total, itbis_amount, itbis_retained, isr_retained, notes, amount_paid, status, created_by, created_at, updated_at)
                       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,\'Pendiente\',?,NOW(),NOW())')
            ->execute([...$vals, current_user()['id'] ?? null]);
        $newId = (int) $pdo->lastInsertId();
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('payable_save: ' . $e->getMessage());
        return [false, 'No se pudo guardar la factura.', 0];
    }
    log_activity('payable', $newId, 'cxp_creada', $supplier['name'] . ' · ' . $docNumber . ' · ' . money_cur($total, $currency));
    return [true, 'Factura de proveedor registrada.', $newId];
}

/** Recalcula lo pagado sumando y ajusta el estado. Dentro de una transacción;
 *  lecturas con FOR UPDATE por lo mismo que other_receivable_recalc(). */
function payable_recalc(PDO $pdo, int $id): void
{
    $pdo->prepare('SELECT id FROM payables WHERE id = ? FOR UPDATE')->execute([$id]);
    $st = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM payable_payments WHERE payable_id = ? FOR UPDATE');
    $st->execute([$id]);
    $paid = round((float) $st->fetchColumn(), 2);
    $row = $pdo->prepare('SELECT * FROM payables WHERE id = ? FOR UPDATE');
    $row->execute([$id]);
    $p = $row->fetch();
    if (!$p || $p['status'] === 'Anulada') {
        return;
    }
    $p['amount_paid'] = $paid;
    $status = payable_balance($p) <= 0.009 ? 'Pagada' : 'Pendiente';
    $pdo->prepare('UPDATE payables SET amount_paid = ?, status = ?, updated_at = NOW() WHERE id = ?')->execute([$paid, $status, $id]);
}

/** Registra un pago a una factura de proveedor. Devuelve [ok, mensaje]. */
function payable_pay(int $id, array $in): array
{
    if (!cxp_available()) {
        return [false, 'El módulo de cuentas por pagar no está disponible.'];
    }
    $amount = round(amount_parse($in['amount'] ?? 0), 2);
    $paidAt = valid_date((string) ($in['paid_at'] ?? '')) ?? date('Y-m-d');
    $method = cx_text($in['method'] ?? '', 40);
    $ref = cx_text($in['reference'] ?? '', 120);
    $note = cx_text($in['note'] ?? '', 255);
    if ($amount <= 0) {
        return [false, 'El pago debe ser mayor que cero.'];
    }
    if ($paidAt > date('Y-m-d')) {
        return [false, 'La fecha del pago no puede ser futura. Para pagos futuros usa «Fecha programada».'];
    }
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $p = fetch_one('SELECT payables.*, suppliers.name AS s_name FROM payables JOIN suppliers ON suppliers.id = payables.supplier_id WHERE payables.id = ? FOR UPDATE', [$id]);
        if (!$p || $p['status'] !== 'Pendiente') {
            $pdo->rollBack();
            return [false, 'Esa factura ya no está pendiente de pago.'];
        }
        $balance = payable_balance($p);
        if ($amount > $balance + 0.009) {
            $pdo->rollBack();
            return [false, 'El pago (' . money_cur($amount, $p['currency']) . ') es mayor que el saldo (' . money_cur($balance, $p['currency']) . ').'];
        }
        $pdo->prepare('INSERT INTO payable_payments (payable_id, amount, paid_at, method, reference, note, created_by, created_at) VALUES (?,?,?,?,?,?,?,NOW())')
            ->execute([$id, $amount, $paidAt, $method ?: null, $ref ?: null, $note ?: null, current_user()['id'] ?? null]);
        payable_recalc($pdo, $id);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('payable_pay: ' . $e->getMessage());
        return [false, 'No se pudo registrar el pago.'];
    }
    log_activity('payable', $id, 'cxp_pago', $p['s_name'] . ' · ' . $p['doc_number'] . ' · ' . money_cur($amount, $p['currency']) . ' · ' . date_es($paidAt) . ($method ? ' · ' . $method : '') . ($ref ? ' · ' . $ref : ''));
    return [true, 'Pago registrado: ' . money_cur($amount, $p['currency']) . ' a ' . $p['s_name'] . '.'];
}

function payable_payment_void(int $paymentId, string $reason): array
{
    $reason = cx_text($reason, 255);
    if ($reason === '') {
        return [false, 'Escribe el motivo de la anulación.'];
    }
    $pdo = db();
    // Localizar fuera de la transacción: ver other_receivable_payment_void().
    $pay = fetch_one('SELECT payable_id FROM payable_payments WHERE id = ?', [$paymentId]);
    if (!$pay) {
        return [false, 'Ese pago ya no existe.'];
    }
    try {
        $pdo->beginTransaction();
        $p = fetch_one('SELECT * FROM payables WHERE id = ? FOR UPDATE', [(int) $pay['payable_id']]);
        $pay = fetch_one('SELECT * FROM payable_payments WHERE id = ? FOR UPDATE', [$paymentId]);
        if (!$p || !$pay) {
            $pdo->rollBack();
            return [false, 'Ese pago ya no existe.'];
        }
        $pdo->prepare('DELETE FROM payable_payments WHERE id = ?')->execute([$paymentId]);
        payable_recalc($pdo, (int) $p['id']);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('payable_payment_void: ' . $e->getMessage());
        return [false, 'No se pudo anular el pago.'];
    }
    log_activity('payable', (int) $p['id'], 'cxp_pago_anulado', 'Motivo: ' . $reason . ' · ' . json_encode($pay, JSON_UNESCAPED_UNICODE));
    return [true, 'Pago anulado; el saldo volvió a la factura.'];
}

/** Anula una factura de proveedor sin pagos (registrada por error, duplicada…). */
function payable_void(int $id, string $reason): array
{
    $reason = cx_text($reason, 255);
    if ($reason === '') {
        return [false, 'Escribe el motivo de la anulación.'];
    }
    $pdo = db();
    try {
        $pdo->beginTransaction();
        $p = fetch_one('SELECT * FROM payables WHERE id = ? FOR UPDATE', [$id]);
        if (!$p || $p['status'] === 'Anulada') {
            $pdo->rollBack();
            return [false, 'Esa factura ya está anulada.'];
        }
        if (db_count('payable_payments', 'payable_id = ?', [$id]) > 0) {
            $pdo->rollBack();
            return [false, 'Tiene pagos registrados: anúlalos primero.'];
        }
        $pdo->prepare("UPDATE payables SET status = 'Anulada', voided_at = NOW(), void_reason = ?, updated_at = NOW() WHERE id = ?")->execute([$reason, $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('payable_void: ' . $e->getMessage());
        return [false, 'No se pudo anular la factura.'];
    }
    log_activity('payable', $id, 'cxp_anulada', $p['doc_number'] . ' · ' . $reason);
    return [true, 'Factura anulada.'];
}

/** Programación de pago: cuándo se piensa pagar y una nota. */
function payable_schedule(int $id, ?string $date, string $note): array
{
    $p = fetch_one("SELECT id, doc_number, notes FROM payables WHERE id = ? AND status = 'Pendiente'", [$id]);
    if (!$p) {
        return [false, 'Esa factura ya no está pendiente de pago.'];
    }
    db()->prepare('UPDATE payables SET scheduled_pay_date = ?, updated_at = NOW() WHERE id = ?')->execute([$date, $id]);
    log_activity('payable', $id, 'cxp_programada', ($date ? 'Pago programado: ' . date_es($date) : 'Sin fecha programada') . ($note !== '' ? ' · ' . cx_text($note, 200) : ''));
    return [true, $date ? 'Pago programado para el ' . date_es($date) . '.' : 'Se quitó la fecha programada.'];
}

/**
 * Facturas de proveedor pendientes, con el mismo formato de fila que
 * cxc_items() (party = proveedor; expected = fecha programada de pago).
 */
function cxp_items(): array
{
    if (!cxp_available()) {
        return [];
    }
    $today = date('Y-m-d');
    $items = [];
    $rows = fetch_all(
        "SELECT payables.*, suppliers.name AS s_name, suppliers.rnc AS s_rnc
           FROM payables JOIN suppliers ON suppliers.id = payables.supplier_id
          WHERE payables.status = 'Pendiente'
          ORDER BY payables.due_date ASC, payables.id ASC"
    );
    foreach ($rows as $r) {
        $balance = payable_balance($r);
        if ($balance <= 0.009) {
            continue;
        }
        $cur = cx_currency($r['currency'] ?? 'DOP');
        $rate = cx_rate($cur, $r['exchange_rate'] ?? 1);
        $docDate = valid_date((string) $r['issue_date']) ?? $today;
        $due = valid_date((string) ($r['due_date'] ?? ''));
        $age = max(0, cx_days($docDate));
        $items[] = [
            'key' => 'p' . (int) $r['id'],
            'source' => 'proveedor',
            'id' => (int) $r['id'],
            'party_id' => (int) $r['supplier_id'],
            'party_name' => (string) $r['s_name'],
            'party_rnc' => (string) ($r['s_rnc'] ?? ''),
            'doc' => (string) $r['doc_number'],
            'ncf' => (string) ($r['ncf'] ?? ''),
            'concept' => (string) ($r['concept'] ?? ''),
            'category' => (string) ($r['category'] ?? ''),
            'doc_date' => $docDate,
            'due_date' => $due,
            'expected' => valid_date((string) ($r['scheduled_pay_date'] ?? '')),
            'note' => '',
            'currency' => $cur,
            'rate' => $rate,
            'total' => (float) $r['total'],
            'net' => payable_net($r),
            'amount_paid' => (float) $r['amount_paid'],
            'balance' => $balance,
            'balance_dop' => round($balance * $rate, 2),
            'age' => $age,
            'overdue_days' => ($due !== null && $due < $today) ? cx_days($due) : 0,
            'days_to_due' => $due !== null ? -cx_days($due) : null,
            'bucket' => cx_age_key($age),
            'raw' => $r,
        ];
    }
    return $items;
}
