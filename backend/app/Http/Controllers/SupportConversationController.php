<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\ChatwootSupport;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class SupportConversationController
{
    public function __invoke(string $ticket, Request $request, ChatwootSupport $support): Response
    {
        $key = hash('sha256', $ticket);
        $session = $request->session();
        $owner = $session->get('support.ticket') === $key
            ? $session->get('support.owner')
            : $support->consume($ticket);
        abort_unless(is_int($owner) && ($token = $support->widgetSession($owner)), 410);
        $session->put(['support.ticket' => $key, 'support.owner' => $owner]);

        return response()->view('support.conversation', ['conversationToken' => $token])
            ->header('Cache-Control', 'no-store, private, max-age=0')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
