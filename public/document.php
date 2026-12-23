<?php
/**
 * Serve an uploaded document.
 *
 * WHY THIS FILE EXISTS
 *
 * Uploads are stored under a random forty-character name and the folder
 * refuses to execute anything, which stops a guessed URL and stops a
 * malicious upload running. But it also means there is no way to open a
 * legitimate document - and an administrator approving identity evidence
 * they cannot look at is not reviewing anything.
 *
 * So the file is served through PHP, which lets authorisation happen
 * before a single byte goes out.
 *
 * WHO MAY SEE WHAT
 *
 *   admin        any document
 *   the owner    their own
 *   anyone else  404
 *
 * The check is against the row's user_id, never against an id in the
 * query string. Note the deliberate 404 rather than 403: "this exists but
 * is not yours" tells a stranger it exists.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/app/includes/bootstrap.php';

$user = current_user();
if (!$user) {
    redirect('login.php');
}

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id) {
    http_response_code(400);
    exit('No document specified.');
}

$stmt = db()->prepare(
    'SELECT id, user_id, original_name, stored_name, mime_type, file_size
     FROM user_documents WHERE id = ?'
);
$stmt->execute([$id]);
$document = $stmt->fetch();

if (!$document) {
    http_response_code(404);
    exit('Not found.');
}

$isAdmin = ($user['role'] ?? '') === 'admin';
$isOwner = (int) $document['user_id'] === (int) $user['id'];

if (!$isAdmin && !$isOwner) {
    http_response_code(404);
    exit('Not found.');
}

/*
 * basename on a value that came from the database, which may look
 * paranoid. It is one line, and it is the difference between a bug in the
 * upload code being a bug, and it being a way to read any file on the
 * disk by storing "../../../app/config/config.php" as a filename.
 */
$path = rtrim((string) config('uploads.directory'), '/\\')
      . DIRECTORY_SEPARATOR
      . basename((string) $document['stored_name']);

if (!is_file($path)) {
    http_response_code(404);
    exit('The file is missing from storage. The database row exists but the file does not.');
}

/*
 * Trust the stored MIME type only if it is one we allowed on upload.
 * Echoing an arbitrary stored string into a Content-Type header lets a
 * tampered row tell the browser to treat a file as HTML, which is how an
 * upload becomes a script running on your own origin.
 */
$allowed = (array) config('uploads.allowed_mime', []);
$mime    = in_array($document['mime_type'], $allowed, true)
    ? (string) $document['mime_type']
    : 'application/octet-stream';

/*
 * inline, so a PDF or an image opens in the browser - the whole point is
 * for a reviewer to look at it without a download round-trip. The
 * filename is sanitised because it is the name the user typed.
 */
$safeName = preg_replace('/[^A-Za-z0-9 ._-]/', '_', (string) $document['original_name']) ?: 'document';

// Belt and braces: whatever the type says, the browser must not sniff.
header('X-Content-Type-Options: nosniff');
header('Content-Type: ' . $mime);
header('Content-Disposition: inline; filename="' . $safeName . '"');
header('Content-Length: ' . (string) filesize($path));

/*
 * The global CSP sets frame-ancestors 'none', which is right for pages
 * and wrong here - it stops the PDF rendering in an iframe on the review
 * page. Relaxed to same-origin for this response only.
 */
header("Content-Security-Policy: default-src 'none'; img-src 'self'; object-src 'self'; frame-ancestors 'self'");

header('Cache-Control: private, max-age=300');

// readfile rather than file_get_contents: streams it, instead of loading
// the whole upload into memory first.
readfile($path);
