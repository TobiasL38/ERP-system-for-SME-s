<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/bootstrap.php';
require_roles(['admin', 'manager', 'sales', 'accountant']);

$id = (int) ($_GET['id'] ?? 0);
if ($id < 1) {
    flash('info', 'Select an invoice to view.');
    redirect('invoices.php');
}
$error = '';
$canRecordPayments = in_array(current_user()['role'], ['admin', 'manager', 'accountant'], true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = post_string('action', 30);
    try {
        $stmt = db()->prepare('SELECT * FROM invoices WHERE id=?');
        $stmt->execute([$id]);
        $invoice = $stmt->fetch();
        if (!$invoice) throw new RuntimeException('Invoice not found.');

        if ($action === 'pay') {
            if (!$canRecordPayments) throw new RuntimeException('You do not have permission to record payments.');
            if ($invoice['status'] === 'void') throw new RuntimeException('This invoice has been voided.');
            if ($invoice['status'] === 'paid') throw new RuntimeException('This invoice is already fully paid.');

            $payDate   = post_string('payment_date', 10);
            $amountRaw = (string) ($_POST['amount'] ?? '');
            $method    = post_string('method', 30);
            $reference = post_string('reference', 100);
            $notes     = post_string('notes', 500);

            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $payDate)) throw new RuntimeException('Enter a valid payment date.');
            if (!is_numeric($amountRaw) || (float) $amountRaw <= 0) throw new RuntimeException('Amount must be greater than zero.');
            if (!in_array($method, ['cash', 'bank_transfer', 'card', 'mobile_money', 'cheque', 'other'], true)) throw new RuntimeException('Choose a valid payment method.');

            $amount = round((float) $amountRaw, 2);
            $epsilon = 0.005;

            db()->beginTransaction();
            $paidStmt = db()->prepare('SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id=?');
            $paidStmt->execute([$id]);
            $alreadyPaid = (float) $paidStmt->fetchColumn();
            $remaining = round((float) $invoice['amount'] - $alreadyPaid, 2);
            if ($amount > $remaining + $epsilon) {
                throw new RuntimeException('Payment exceeds the outstanding balance. Remaining: ' . money($remaining));
            }

            db()->prepare('INSERT INTO payments (invoice_id, payment_date, amount, method, reference, notes, received_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$id, $payDate, $amount, $method, $reference ?: null, $notes ?: null, current_user()['id']]);

            $newPaid = round($alreadyPaid + $amount, 2);
            $newStatus = $newPaid >= (float) $invoice['amount'] - $epsilon ? 'paid' : 'part_paid';
            db()->prepare('UPDATE invoices SET status=? WHERE id=?')->execute([$newStatus, $id]);
            db()->commit();
            flash('success', 'Payment recorded. Invoice is now ' . str_replace('_', ' ', $newStatus) . '.');
            redirect('invoice.php?id=' . $id);
        }

        if ($action === 'void') {
            if (current_user()['role'] !== 'admin') throw new RuntimeException('Only an administrator can void invoices.');
            $paidStmt = db()->prepare('SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id=?');
            $paidStmt->execute([$id]);
            if ((float) $paidStmt->fetchColumn() > 0) throw new RuntimeException('Cannot void an invoice that already has payments.');
            db()->prepare('UPDATE invoices SET status="void" WHERE id=?')->execute([$id]);
            flash('success', 'Invoice voided.');
            redirect('invoice.php?id=' . $id);
        }
    } catch (RuntimeException $exception) {
        if (db()->inTransaction()) db()->rollBack();
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        if (db()->inTransaction()) db()->rollBack();
        $error = 'The operation failed. Please try again.';
    }
}

$stmt = db()->prepare(
    'SELECT i.*, so.order_number, so.order_date, so.subtotal, so.tax_amount, so.total_amount, so.vat_rate, so.status AS order_status,
            c.name AS customer_name, c.email AS customer_email, c.phone AS customer_phone, c.address AS customer_address
     FROM invoices i
     JOIN sales_orders so ON so.id = i.order_id
     JOIN customers c ON c.id = so.customer_id
     WHERE i.id=?'
);
$stmt->execute([$id]);
$invoice = $stmt->fetch();
if (!$invoice) {
    flash('error', 'Invoice not found.');
    redirect('invoices.php');
}

$itemStmt = db()->prepare('SELECT soi.*, p.name, p.sku FROM sales_order_items soi JOIN products p ON p.id = soi.product_id WHERE soi.order_id=? ORDER BY soi.id');
$itemStmt->execute([$invoice['order_id']]);
$items = $itemStmt->fetchAll();

$payStmt = db()->prepare('SELECT p.*, u.full_name FROM payments p LEFT JOIN users u ON u.id = p.received_by WHERE p.invoice_id=? ORDER BY p.payment_date, p.id');
$payStmt->execute([$id]);
$payments = $payStmt->fetchAll();

$totalPaid = 0.0;
foreach ($payments as $payment) {
    $totalPaid += (float) $payment['amount'];
}
$balance = round((float) $invoice['amount'] - $totalPaid, 2);

$statusPill = match ($invoice['status']) {
    'paid'      => 'success',
    'part_paid' => 'info',
    'void'      => 'neutral',
    default     => 'warning',
};
require __DIR__ . '/includes/header.php';
?>
<?php if ($error !== ''): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>

<section class="order-banner">
    <div>
        <span class="eyebrow">INVOICE</span>
        <h2><?= e($invoice['invoice_number']) ?> · <?= e($invoice['customer_name']) ?></h2>
        <p>Issued <?= e(format_day($invoice['invoice_date'])) ?> · Due <?= e(format_day($invoice['due_date'])) ?> · Order <a class="text-link" href="sale.php?id=<?= (int) $invoice['order_id'] ?>"><?= e($invoice['order_number']) ?></a></p>
    </div>
    <div class="order-meta">
        <span class="pill pill-<?= $statusPill ?>"><?= e(ucfirst(str_replace('_', ' ', $invoice['status']))) ?></span>
        <a class="text-link" href="invoices.php">← All invoices</a>
        <button class="button button-secondary button-small" onclick="window.print()">🖨 Print / PDF</button>
    </div>
</section>

<section class="split-layout">
    <!-- LEFT PANEL: Record Payment -->
    <article class="panel form-panel">
        <div class="panel-heading"><div><h2>Record payment</h2><p>Balance: <?= e(money($balance)) ?></p></div></div>
        <?php if ($invoice['status'] === 'paid'): ?>
            <div class="empty-state compact"><strong>Invoice fully paid</strong><p>This invoice has been settled in full.</p></div>
        <?php elseif ($invoice['status'] === 'void'): ?>
            <div class="empty-state compact"><strong>Invoice voided</strong><p>No further payments can be recorded.</p></div>
        <?php elseif (!$canRecordPayments): ?>
            <div class="empty-state compact"><strong>Read-only</strong><p>Only managers, accountants and administrators can record payments.</p></div>
        <?php else: ?>
            <form method="post" class="form-stack">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="pay">
                <div class="field-grid">
                    <div><label for="payment_date">Payment date *</label><input id="payment_date" name="payment_date" type="date" required value="<?= e(date('Y-m-d')) ?>"></div>
                    <div><label for="amount">Amount (KSh) *</label><input id="amount" name="amount" type="number" min="0.01" step="0.01" max="<?= e(number_format($balance, 2, '.', '')) ?>" required value="<?= e(number_format($balance, 2, '.', '')) ?>"></div>
                </div>
                <div><label for="method">Method *</label>
                    <select id="method" name="method" required>
                        <option value="cash">Cash</option>
                        <option value="bank_transfer">Bank transfer</option>
                        <option value="mobile_money">Mobile money</option>
                        <option value="card">Card</option>
                        <option value="cheque">Cheque</option>
                        <option value="other">Other</option>
                    </select>
                </div>
                <div><label for="reference">Reference</label><input id="reference" name="reference" maxlength="100" placeholder="Txn / receipt number"></div>
                <div><label for="notes">Notes</label><textarea id="notes" name="notes" maxlength="500" rows="2"></textarea></div>
                <button class="button button-primary" type="submit">Record payment</button>
            </form>
        <?php endif; ?>

        <?php if (current_user()['role'] === 'admin' && $invoice['status'] !== 'void' && $totalPaid == 0.0): ?>
            <form method="post" data-confirm="Void this invoice? This cannot be undone." style="margin-top:14px">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="void">
                <button class="button button-quiet button-small" type="submit">Void invoice</button>
            </form>
        <?php endif; ?>
    </article>

    <!-- RIGHT PANEL: Invoice Document (Using Inline Styles for guaranteed layout) -->
    <article class="panel list-panel">
        
        <!-- Header -->
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem; padding-bottom: 1.5rem; border-bottom: 2px solid #e2e8f0;">
            <div style="font-size: 1.5rem; font-weight: 800; color: #1e293b; text-transform: uppercase; letter-spacing: 1px;">
                <?= e(get_setting('company_name', 'YOUR LOGO')) ?>
            </div>
            <div style="font-size: 1rem; color: #64748b; font-weight: 600;">
                NO. <?= e($invoice['invoice_number']) ?>
            </div>
        </div>

        <h1 style="font-size: 3rem; font-weight: 900; color: #0f172a; margin: 1rem 0; letter-spacing: 2px;">INVOICE</h1>

        <div style="font-size: 0.95rem; color: #475569; margin-bottom: 2rem;">
            <strong>Date:</strong> <?= e(format_day($invoice['invoice_date'])) ?>
        </div>

        <!-- Billed To & From (Forced side-by-side layout) -->
        <div style="display: flex; justify-content: space-between; gap: 2rem; margin-bottom: 2rem; padding: 1.5rem; background: #f8fafc; border-radius: 8px;">
            
            <!-- Billed To (Customer) -->
            <div style="flex: 1;">
                <h3 style="font-size: 0.85rem; text-transform: uppercase; color: #64748b; margin-top: 0; margin-bottom: 0.5rem; letter-spacing: 0.5px;">Billed to:</h3>
                <p style="margin: 0 0 0.5rem 0; font-weight: 700; color: #0f172a; font-size: 0.95rem;"><?= e($invoice['customer_name']) ?></p>
                <?php if ($invoice['customer_address']): ?>
                    <p style="margin: 0 0 0.5rem 0; color: #334155; font-size: 0.95rem; line-height: 1.5;"><?= e($invoice['customer_address']) ?></p>
                <?php endif; ?>
                <p style="margin: 0; color: #334155; font-size: 0.95rem; line-height: 1.5;">
                    <?= e($invoice['customer_email'] ?: 'No email recorded') ?> 
                    <?= $invoice['customer_phone'] ? ' • ' . e($invoice['customer_phone']) : '' ?>
                </p>
            </div>
            
            <!-- From (Your Company) -->
            <div style="flex: 1;">
                <h3 style="font-size: 0.85rem; text-transform: uppercase; color: #64748b; margin-top: 0; margin-bottom: 0.5rem; letter-spacing: 0.5px;">From:</h3>
                <p style="margin: 0 0 0.5rem 0; font-weight: 700; color: #0f172a; font-size: 0.95rem;"><?= e(get_setting('company_name', 'SME ERP Solutions')) ?></p>
                <p style="margin: 0 0 0.5rem 0; color: #334155; font-size: 0.95rem; line-height: 1.5;"><?= e(get_setting('company_address', '123 Business Road, Nairobi')) ?></p>
                <p style="margin: 0; color: #334155; font-size: 0.95rem; line-height: 1.5;"><?= e(get_setting('company_email', 'support@smeerp.com')) ?> • <?= e(get_setting('company_phone', '0700 000 000')) ?></p>
            </div>

        </div>

        <!-- Items Table -->
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Item</th>
                        <th>Quantity</th>
                        <th>Price</th>
                        <th>Amount</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($items as $item): ?>
                    <tr>
                        <td><strong><?= e($item['name']) ?></strong><small class="table-subtext"><?= e($item['sku']) ?></small></td>
                        <td><?= e(number_format((float) $item['quantity'], 0)) ?></td>
                        <td><?= e(money($item['unit_price'])) ?></td>
                        <td><?= e(money($item['line_total'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <!-- Totals -->
        <div style="margin-top: 1.5rem; padding-top: 1.5rem; border-top: 1px solid #e2e8f0;">
            <div style="display: flex; justify-content: space-between; padding: 0.5rem 0; color: #475569;"><span>Subtotal</span><span><?= e(money($invoice['subtotal'])) ?></span></div>
            <div style="display: flex; justify-content: space-between; padding: 0.5rem 0; color: #475569;"><span>VAT (<?= e(number_format((float) $invoice['vat_rate'], 2)) ?>%)</span><span><?= e(money($invoice['tax_amount'])) ?></span></div>
            <div style="display: flex; justify-content: space-between; padding: 0.75rem 0; font-weight: 700; border-top: 1px solid #cbd5e1; color: #0f172a; font-size: 1.1rem;"><span>Total</span><span><?= e(money($invoice['amount'])) ?></span></div>
            <div style="display: flex; justify-content: space-between; padding: 0.5rem 0; color: #475569;"><span>Total paid</span><span><?= e(money($totalPaid)) ?></span></div>
            <div style="display: flex; justify-content: space-between; padding: 0.75rem 0; font-weight: 700; border-top: 1px solid #cbd5e1; color: #0f172a; font-size: 1.1rem;"><span>Balance due</span><span><?= e(money($balance)) ?></span></div>
        </div>

        <!-- Footer Notes -->
        <div style="margin-top: 2rem; padding-top: 1.5rem; border-top: 1px dashed #cbd5e1; font-size: 0.9rem; color: #475569;">
            <p style="margin: 0.25rem 0;">
                <strong>Payment method:</strong> 
                <?php if ($invoice['status'] === 'paid'): ?>
                    Fully Paid
                <?php elseif (!empty($payments)): ?>
                    <?= e(ucwords(str_replace('_', ' ', $payments[0]['method']))) ?> (Partial)
                <?php else: ?>
                    Pending
                <?php endif; ?>
            </p>
            <p style="margin: 0.25rem 0;"><strong>Note:</strong> Thank you for choosing us!</p>
        </div>

        <h3 style="margin:22px 0 12px;font:800 13px Manrope,sans-serif">Payment history</h3>
        <?php if (!$payments): ?>
            <div class="empty-state compact"><strong>No payments yet</strong><p>Recorded payments will appear here.</p></div>
        <?php else: ?>
            <div class="table-wrap"><table>
                <thead><tr><th>Date</th><th>Amount</th><th>Method</th><th>Reference</th><th>Recorded by</th></tr></thead>
                <tbody>
                <?php foreach ($payments as $payment): ?>
                    <tr>
                        <td><?= e(format_day($payment['payment_date'])) ?></td>
                        <td><?= e(money($payment['amount'])) ?></td>
                        <td><?= e(ucwords(str_replace('_', ' ', $payment['method']))) ?></td>
                        <td><?= e($payment['reference'] ?: '—') ?></td>
                        <td><?= e($payment['full_name'] ?? 'System') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php endif; ?>
    </article>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>