<?php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => response()->json(['name' => 'MyCondo API']));
Route::get('/payments/return', function (Request $request) {
    // CHANGED: also treat a failed Billplz payment as cancelled
        // Stripe sends ?status=...; Billplz sends billplz[paid]=true|false.
    // Only this boolean decides the page, so nothing from the URL is ever printed.
    $billplz = $request->query('billplz');
    $cancelled = $request->query('status') === 'cancelled'
        || (is_array($billplz) && ($billplz['paid'] ?? null) !== 'true');

    $title = $cancelled ? 'Payment cancelled' : 'Payment received';
    $message = $cancelled
        ? 'No charge was made.'
        : 'Thank you. Your invoice will show as paid in a few seconds.';
    $link = 'mycondo://payments/return?status=' . ($cancelled ? 'cancelled' : 'success');

    return response(<<<HTML
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{$title}</title>
<style>
body{font-family:system-ui,sans-serif;text-align:center;padding:48px 24px}
a{display:inline-block;margin-top:24px;padding:12px 20px;background:#2563eb;color:#fff;border-radius:8px;text-decoration:none}
.hint{color:#738096;font-size:13px;margin-top:20px}
</style>
</head>
<body>
<h1>{$title}</h1>
<p>{$message}</p>
<a href="{$link}">Return to MyCondo</a>
<p class="hint">If nothing happens, close this window to go back to the app.</p>
</body>
</html>
HTML);
});