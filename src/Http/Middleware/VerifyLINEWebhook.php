<?php

namespace Koramit\LaravelLINEBot\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyLINEWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        $channelSecret = config('line.bot_channel_secret');
        if (! is_string($channelSecret) || trim($channelSecret) === '') {
            abort(404);
        }

        if ($request->route('botChannelSecret') !== null
            && ! hash_equals($channelSecret, (string) $request->route('botChannelSecret'))) {
            abort(404);
        }

        $hash = hash_hmac('sha256', $request->getContent(), $channelSecret, true);
        $signature = base64_encode($hash);
        $providedSignature = (string) $request->header('x-line-signature', '');

        if (! hash_equals($signature, $providedSignature)) {
            abort(404);
        }

        return $next($request);
    }
}
