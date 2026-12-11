<?php

declare(strict_types=1);

namespace App\Http\Controllers\API;

use App\Services\SupportCaseService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ChatwootReportWebhookController
{
    public function __invoke(Request $request, SupportCaseService $cases): Response
    {
        $secret = (string) config('services.chatwoot.report_webhook_secret');
        $timestamp = (string) $request->header('X-Chatwoot-Timestamp');
        abort_unless($secret !== '' && ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= 300, 403);
        $signature = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret);
        abort_unless(hash_equals($signature, (string) $request->header('X-Chatwoot-Signature')), 403);

        if ($request->input('event') !== 'message_created' || $request->input('message_type') !== 'outgoing'
            || $request->input('private') !== false || (int) $request->input('account.id') !== (int) config('services.chatwoot.account_id')
            || (int) $request->input('inbox.id') !== (int) config('services.chatwoot.report_inbox_id')) {
            return response()->noContent();
        }

        $messageId = (int) $request->input('id');
        abort_unless($messageId > 0, 422);
        $cases->recordChatwootReply((int) $request->input('inbox.id'), (int) $request->input('conversation.id'), $messageId);

        return response()->noContent();
    }
}
