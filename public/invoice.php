<?php
/**
 * An invoice, as a page.
 *
 * The document itself lives in app/views/invoice-document.php, because
 * the email attachment renders the same template. This file only decides
 * who is allowed to see it.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/includes/bootstrap.php';
require dirname(__DIR__) . '/app/includes/invoices.php';

$user = current_user();
if (!$user) {
    redirect('login.php');
}

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) {
    http_response_code(400);
    exit('No invoice specified.');
}

$invoice = get_invoice($id);
if (!$invoice) {
    http_response_code(404);
    exit('Invoice not found.');
}

$isAdmin = ($user['role'] ?? '') === 'admin';
$isOwner = (int) $invoice['student_id'] === (int) $user['id'];

if (!$isAdmin && !$isOwner) {
    /* 404 rather than 403. Telling a stranger "this exists but is not
       yours" confirms it exists, which is how someone maps out how many
       invoices you have issued by walking the ids. */
    http_response_code(404);
    exit('Invoice not found.');
}

$standalone = true;
$backUrl    = url($isAdmin
    ? 'admin-booking.php?id=' . (int) $invoice['booking_id']
    : 'dashboard.php');

require dirname(__DIR__) . '/app/views/invoice-document.php';
