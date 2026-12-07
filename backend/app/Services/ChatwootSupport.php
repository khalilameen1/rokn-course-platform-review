<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\EraseChatwootContact;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class ChatwootSupport
{
    public function account(): string
    {
        return rtrim((string) config('services.chatwoot.url'), '/').'/api/v1/accounts/'.config('services.chatwoot.account_id');
    }

    public function openUrl(User $user): string
    {
        $this->prepareContact($user);
        $ticket = Str::random(64);
        $this->tickets()->put('support:open:'.hash('sha256', $ticket), (int) $user->id, 60);

        return route('support.conversation', $ticket);
    }

    public function consume(string $ticket): ?int
    {
        $key = 'support:open:'.hash('sha256', $ticket);
        $cache = $this->tickets();
        $owner = $cache->lock($key.':consume', 5)->get(fn () => $cache->pull($key));

        return is_int($owner) ? $owner : null;
    }

    public function widgetSession(int $owner): ?string
    {
        $token = DB::table('chatwoot_contacts as contacts')
            ->join('users', 'users.id', '=', 'contacts.user_id')
            ->whereNull('users.deleted_at')->where('contacts.user_id', $owner)
            ->where('contacts.account', $this->account())->value('contacts.widget_token');

        return is_string($token) ? Crypt::decryptString($token) : null;
    }

    private function tickets(): \Illuminate\Cache\Repository
    {
        $store = (string) config('cache.default');

        // Mobile and its browser make separate HTTP requests, including on the local server.
        return Cache::store($store === 'array' ? 'file' : $store);
    }

    private function prepareContact(User $user): void
    {
        $url = rtrim((string) config('services.chatwoot.url'), '/');
        $website = (string) config('services.chatwoot.website_token');
        $secret = (string) config('services.chatwoot.identity_secret');
        abort_unless($url && $website && $secret && config('services.chatwoot.account_id') && config('services.chatwoot.api_token'), 503);

        // If Chatwoot accepts the identity but its reply is lost, deletion can still find the remote contact.
        DB::table('chatwoot_contacts')->insertOrIgnore(['user_id' => $user->id, 'account' => $this->account()]);
        DB::transaction(function () use ($user, $url, $website, $secret): void {
            // Deletion takes this same row lock. No contact can be attached after the account is erased.
            $user = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $contact = DB::table('chatwoot_contacts')->where('user_id', $user->id)->first();
            $account = $this->account();
            abort_if($contact && $contact->account !== $account, 503);
            $token = $contact?->widget_token ? Crypt::decryptString($contact->widget_token) : '';
            if (! $contact?->verified_at || now()->subDay()->greaterThan($contact->verified_at)) {
                $inboxes = Http::withHeaders(['api_access_token' => config('services.chatwoot.api_token')])
                    ->connectTimeout(2)->timeout(5)->get($account.'/inboxes')->throw()->json('payload');
                $inbox = collect($inboxes)->firstWhere('website_token', $website);
                abort_unless(($inbox['hmac_mandatory'] ?? false) === true, 503);
                $client = Http::acceptJson()->connectTimeout(2)->timeout(5);
                $query = '?'.http_build_query(['website_token' => $website]);
                $config = $client->withHeaders(['X-Auth-Token' => $token])->post($url.'/api/v1/widget/config'.$query)->throw();
                $token = $config->json('website_channel_config.auth_token');
                if (! is_string($token) || $token === '') {
                    throw new RuntimeException('Chatwoot did not issue a widget session.');
                }
                $identifier = 'rokn-user-'.$user->id;
                $identity = $client->replaceHeaders(['X-Auth-Token' => $token])
                    ->patch($url.'/api/v1/widget/contact/set_user'.$query, [
                        'identifier' => $identifier,
                        'identifier_hash' => hash_hmac('sha256', $identifier, $secret),
                        'name' => (string) ($user->name_ar ?: $identifier),
                        'custom_attributes' => [
                            'rokn_student' => \App\Filament\Resources\StudentResource::getUrl('view', ['record' => $user->id], panel: 'operations'),
                        ],
                    ])->throw();
                $id = filter_var($identity->json('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if (! $id || ($contact?->contact_id && (int) $contact->contact_id !== $id)) {
                    throw new RuntimeException('Chatwoot returned an unexpected contact.');
                }
                $token = $identity->json('widget_auth_token') ?: $token;
                DB::table('chatwoot_contacts')->updateOrInsert(['user_id' => $user->id], [
                    'contact_id' => $id, 'account' => $account, 'widget_token' => Crypt::encryptString($token), 'verified_at' => now(),
                ]);
            }

        });
    }

    private function deletedContacts(): \Illuminate\Database\Query\Builder
    {
        return DB::table('chatwoot_contacts as c')->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->where(fn ($query) => $query->whereNull('u.id')->orWhereNotNull('u.deleted_at'))
            ->select('c.user_id', 'c.contact_id', 'c.account');
    }

    public function queueDeletedContacts(): void
    {
        foreach ($this->deletedContacts()->lazyById(200, 'c.user_id', 'user_id') as $contact) {
            EraseChatwootContact::dispatch((int) $contact->user_id);
        }
    }

    public function eraseDeletedContact(int $userId): void
    {
        $contact = $this->deletedContacts()->where('c.user_id', $userId)->first();
        if (! $contact) {
            return;
        }

        // A numeric contact ID belongs to one Chatwoot installation and account.
        if ($contact->account !== $this->account() || ! config('services.chatwoot.api_token')) {
            throw new RuntimeException('Chatwoot contact deletion requires the original account.');
        }
        $client = Http::withHeaders(['api_access_token' => config('services.chatwoot.api_token')])->connectTimeout(2)->timeout(8);
        $id = $contact->contact_id;
        if (! $id) {
            $identifier = 'rokn-user-'.$contact->user_id;
            $matches = $client->post($contact->account.'/contacts/filter', ['payload' => [[
                'attribute_key' => 'identifier', 'filter_operator' => 'equal_to', 'values' => [$identifier],
            ]]])->throw()->json('payload');
            if (! is_array($matches)) {
                throw new RuntimeException('Chatwoot returned an invalid contact lookup.');
            }
            $id = collect($matches)->firstWhere('identifier', $identifier)['id'] ?? null;
        }
        if ($id) {
            $response = $client->delete($contact->account.'/contacts/'.$id);
            if (! $response->notFound()) {
                $response->throw();
            }
        }
        DB::table('chatwoot_contacts')->where('user_id', $contact->user_id)->delete();
    }
}
