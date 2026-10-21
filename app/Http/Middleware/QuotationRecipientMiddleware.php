<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Errors\ErrorResponder;
use Closure;
use Domain\BusinessFinance\Services\QuotationRecipientService;
use Domain\Errors\DomainException;
use Illuminate\Http\Request;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Redis;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class QuotationRecipientMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $headers = [];
        $requestId = $request->attributes->get('request_id');
        $requestId = is_string($requestId) ? $requestId : null;
        try {
            app(QuotationRecipientService::class)->available();
            if (strlen($request->getContent()) > 8192 || strlen((string) $request->header('X-Quotation-Token', '')) > 256
                || $request->query->count() !== 0 || ! $request->isJson()) {
                return $this->secure(ErrorResponder::respond('BUSINESS_FINANCE_INVALID_INPUT', 'Bounded JSON request without query parameters required.', 422, $requestId));
            }
            $decision = $request->route()?->defaults['recipient_action'] === 'decision';
            $ipLimit = config('business_finance.public_ip_limit');
            $tokenLimit = config($decision ? 'business_finance.public_decision_limit' : 'business_finance.public_token_limit');
            $secret = config('app.key');
            if (! is_int($ipLimit) || $ipLimit < 1 || $ipLimit > 1000 || ! is_int($tokenLimit) || $tokenLimit < 1 || $tokenLimit > 1000 || ! is_string($secret) || $secret === '') {
                throw new RuntimeException('Recipient limiter configuration unavailable.');
            }
            $address = $request->server('REMOTE_ADDR');
            if (! is_string($address) || $address === '' || strlen($address) > 128) {
                throw new RuntimeException('Recipient network identity unavailable.');
            }
            $ip = hash_hmac('sha256', $address, $secret);
            $token = hash('sha256', (string) $request->header('X-Quotation-Token', ''));
            $connection = Redis::connection('finance_public');
            if (! $connection instanceof PhpRedisConnection) {
                throw new RuntimeException('Recipient limiter requires the configured phpredis client.');
            }
            $result = $connection->eval(<<<'LUA'
local a = redis.call('INCR', KEYS[1])
if a == 1 then redis.call('PEXPIRE', KEYS[1], 60000) end
local b = redis.call('INCR', KEYS[2])
if b == 1 then redis.call('PEXPIRE', KEYS[2], 60000) end
local ta = redis.call('PTTL', KEYS[1])
local tb = redis.call('PTTL', KEYS[2])
if ta < 0 or tb < 0 or a < 1 or b < 1 then return {-1, 0, 0, 0} end
local ttl = math.max(ta, tb)
local allowed = 1
if a > tonumber(ARGV[1]) or b > tonumber(ARGV[2]) then allowed = 0 end
return {allowed, math.min(tonumber(ARGV[1])-a, tonumber(ARGV[2])-b), ttl, math.min(tonumber(ARGV[1]),tonumber(ARGV[2]))}
LUA, 2, 'bf:recipient:{limits}:ip:'.$ip, 'bf:recipient:{limits}:'.($decision ? 'decision:' : 'view:').$token, $ipLimit, $tokenLimit);
            if (! is_array($result) || count($result) !== 4 || ! in_array((int) $result[0], [0, 1], true) || (int) $result[2] < 0) {
                throw new RuntimeException('Recipient limiter state unavailable.');
            }
            $seconds = max(1, (int) ceil((int) $result[2] / 1000));
            $headers = ['RateLimit-Limit' => (string) $result[3], 'RateLimit-Remaining' => (string) max(0, (int) $result[1]),
                'RateLimit-Reset' => (string) (time() + $seconds)];
            if ((int) $result[0] === 0) {
                return $this->secure(ErrorResponder::respond('RATE_LIMIT_EXCEEDED', 'Recipient request limit exceeded.', 429, $requestId, retryable: true), [...$headers, 'Retry-After' => (string) $seconds]);
            }
            $response = $next($request);
        } catch (DomainException $e) {
            $response = ErrorResponder::fromDomain($e, $requestId);
        } catch (Throwable) {
            // No exception details, request headers, capability or payload in error/log output.
            $headers = ['RateLimit-Limit' => '0', 'RateLimit-Remaining' => '0', 'RateLimit-Reset' => (string) (time() + 1), 'Retry-After' => '1'];
            $response = ErrorResponder::respond('RECIPIENT_ACCESS_UNAVAILABLE', 'Recipient access temporarily unavailable.', 503, $requestId, retryable: true);
        }

        return $this->secure($response, $headers);
    }

    /** @param array<string, string> $headers */
    private function secure(Response $response, array $headers = []): Response
    {
        $response->headers->add([...$headers, 'Cache-Control' => 'no-store, private', 'Pragma' => 'no-cache',
            'Referrer-Policy' => 'no-referrer', 'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'", 'X-Content-Type-Options' => 'nosniff']);

        return $response;
    }
}
