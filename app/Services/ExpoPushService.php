<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class ExpoPushService
{
    private const ENDPOINT = 'https://exp.host/--/api/v2/push/send';

    // Projet Expo officiel de BIG BOSS : tout jeton étranger (ex. Binho Flash) est purgé.
    private const EXPECTED_EXPERIENCE = '@achille62/big-boss-mobile';

    // Expo accepte jusqu'à 100 messages par requête.
    private const BATCH_SIZE = 100;

    public function sendToActiveUsers(string $title, string $body, array $data = []): int
    {
        return $this->sendToUsers(User::query(), $title, $body, $data);
    }

    /**
     * Envoie à une sélection d'utilisateurs (ex. abonnés VIP Gold) ; seuls les comptes actifs
     * avec un appareil enregistré sont visés.
     *
     * @param Builder<User> $users
     */
    public function sendToUsers(Builder $users, string $title, string $body, array $data = []): int
    {
        $sent = 0;
        $seenTokens = [];

        $users
            ->where('is_active', true)
            ->whereNotNull('fcm_token')
            ->where('fcm_token', 'like', 'ExponentPushToken[%')
            ->select(['id', 'fcm_token'])
            ->chunkById(self::BATCH_SIZE, function ($users) use ($title, $body, $data, &$sent, &$seenTokens) {
                $uniqueUsers = $users->filter(function (User $user) use (&$seenTokens) {
                    $tok = (string) $user->fcm_token;
                    if ($tok === '' || isset($seenTokens[$tok])) {
                        return false;
                    }
                    $seenTokens[$tok] = true;

                    return true;
                });

                if ($uniqueUsers->isEmpty()) {
                    return;
                }

                $messages = $uniqueUsers
                    ->map(fn (User $user) => $this->message($user->fcm_token, $title, $body, $data))
                    ->values()
                    ->all();

                if ($this->post($messages, ['user_ids' => $uniqueUsers->pluck('id')->all()])) {
                    $sent += count($messages);
                }
            });

        return $sent;
    }

    /**
     * @return string|null null si Expo a accepté la notification, sinon la raison de l'échec.
     */
    public function sendToUser(User $user, string $title, string $body, array $data = []): ?string
    {
        $token = $user->fcm_token;

        if (! $token || ! str_starts_with($token, 'ExponentPushToken[')) {
            return 'Aucun appareil enregistré pour cet utilisateur.';
        }

        $errors = [];
        $sent = $this->post([$this->message($token, $title, $body, $data)], ['user_id' => $user->id], $errors);

        return $sent && $errors === [] ? null : ($errors[0] ?? 'Le service Expo est injoignable.');
    }

    private function message(string $token, string $title, string $body, array $data): array
    {
        return [
            'to' => $token,
            'title' => $title,
            'body' => $body,
            'sound' => 'default',
            'priority' => 'high',
            // Identifiant TECHNIQUE du canal Android créé par l'app BIG BOSS (affiché « Alertes BIG BOSS »
            // sur le téléphone). Hérité du fork : NE PAS le renommer, les APK déjà installés ne
            // connaissent que celui-ci (sinon notifications sans son ni bannière).
            'channelId' => 'binho_alerts',
            'interruptionLevel' => 'active',
            'data' => $data,
        ];
    }

    /**
     * @param array<int, string> $errors raisons des refus renvoyées par Expo
     */
    private function post(array $messages, array $context, array &$errors = []): bool
    {
        try {
            $response = Http::connectTimeout(8)
                ->timeout(20)
                ->retry(
                    2,
                    1200,
                    fn (Throwable $exception): bool => $exception instanceof ConnectionException
                        || ($exception instanceof RequestException
                            && ($exception->response->serverError() || $exception->response->status() === 429)),
                    throw: false,
                )
                ->acceptJson()
                ->post(self::ENDPOINT, $messages);

            if (! $response->successful()) {
                $body = $response->body();

                if (str_contains($body, 'PUSH_TOO_MANY_EXPERIENCE_IDS')) {
                    $details = $response->json('errors.0.details');
                    $foreignTokens = [];

                    if (is_array($details)) {
                        foreach ($details as $experience => $tokens) {
                            if ($experience !== self::EXPECTED_EXPERIENCE && is_array($tokens)) {
                                foreach ($tokens as $tok) {
                                    if (is_string($tok) && $tok !== '') {
                                        $foreignTokens[] = $tok;
                                    }
                                }
                            }
                        }
                    }

                    if ($foreignTokens !== []) {
                        $foreignTokens = array_values(array_unique($foreignTokens));
                        User::query()->whereIn('fcm_token', $foreignTokens)->update(['fcm_token' => null]);
                        Log::warning('Jetons Expo étrangers purgés de BIG BOSS.', [
                            'count' => count($foreignTokens),
                            'tokens' => $foreignTokens,
                        ]);

                        $cleanMessages = array_values(array_filter(
                            $messages,
                            fn (array $m) => ! in_array($m['to'] ?? '', $foreignTokens, true),
                        ));

                        return $cleanMessages !== []
                            ? $this->post($cleanMessages, [...$context, 'purged_foreign' => count($foreignTokens)], $errors)
                            : false;
                    }
                }

                Log::warning('Notification Expo non envoyée.', [
                    ...$context,
                    'status' => $response->status(),
                    'body' => $body,
                ]);

                return false;
            }

            $tickets = $response->json('data') ?? [];
            $this->forgetInvalidTokens($messages, $tickets);

            foreach ($tickets as $ticket) {
                if (($ticket['status'] ?? null) === 'error') {
                    $errors[] = trim(($ticket['details']['error'] ?? 'Erreur') . ' : ' . ($ticket['message'] ?? ''));
                }
            }

            if ($errors !== []) {
                Log::warning('Notifications Expo refusées.', [...$context, 'errors' => array_slice(array_unique($errors), 0, 5)]);
            }

            return true;
        } catch (Throwable $exception) {
            Log::warning('Erreur lors de l’envoi de la notification Expo.', [
                ...$context,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Efface les tokens des téléphones où l'app a été désinstallée, pour ne plus les solliciter.
     */
    private function forgetInvalidTokens(array $messages, array $tickets): void
    {
        foreach ($tickets as $index => $ticket) {
            if (($ticket['details']['error'] ?? null) === 'DeviceNotRegistered' && isset($messages[$index])) {
                User::query()
                    ->where('fcm_token', $messages[$index]['to'])
                    ->update(['fcm_token' => null]);
            }
        }
    }
}
