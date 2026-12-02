<?php

namespace Koramit\LaravelLINEBot\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Koramit\LaravelLINEBot\HandleWebhook;

class LINEWebhookController
{
    public function __invoke(Request $request, HandleWebhook $action): JsonResponse
    {
        $ids = $action->store($request->all());

        foreach ($ids as $id) {
            defer(fn () => $action->process($id));
        }

        return new JsonResponse(status: 204);
    }
}
