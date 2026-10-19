<?php

declare(strict_types=1);

// CLI-only browser-test fixture. Uses actual controller responses; never serves HTTP or calls AWS.
use App\Http\Controllers\StaffReviewerController;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$app->instance('env', 'staging');
config([
    'app.debug' => false, 'staff_reviewer.enabled' => true,
    'staff_reviewer.origin' => 'https://review.furaia.invalid',
    'staff_reviewer.cognito_origin' => 'https://furaia-reviewer-test.auth.af-south-1.amazoncognito.com',
    'staff_auth.enabled' => true, 'staff_auth.driver' => 'cognito',
    'staff_cognito.session_transport' => 'broker', 'staff_cognito.session_broker_enabled' => true,
    'staff_cognito.session_check_enabled' => true,
    'staff_cognito.issuer' => 'https://cognito-idp.af-south-1.amazonaws.com/af-south-1_BrowserFixture',
    'staff_cognito.client_id' => 'browserfixture123',
]);
$controller = new StaffReviewerController;
$paths = ['/staff/reviewer', '/staff/callback', '/staff/signed-out', '/staff/reviewer/config',
    '/staff/reviewer/assets/core.mjs', '/staff/reviewer/assets/reviewer.mjs', '/staff/reviewer/assets/reviewer.css'];
$results = [];
foreach ($paths as $path) {
    $request = Request::create('https://review.furaia.invalid'.$path);
    $response = $controller->gate($request, static function () use ($controller, $path): Response {
        if ($path === '/staff/reviewer/config') {
            return $controller->configuration();
        }
        if (str_starts_with($path, '/staff/reviewer/assets/')) {
            return $controller->asset(basename($path));
        }

        return $controller->page();
    });
    $headers = [];
    foreach ($response->headers->all() as $name => $values) {
        $headers[$name] = implode(', ', $values);
    }
    $results[$path] = ['status' => $response->getStatusCode(), 'headers' => $headers, 'body' => base64_encode((string) $response->getContent())];
}
echo json_encode($results, JSON_THROW_ON_ERROR);
