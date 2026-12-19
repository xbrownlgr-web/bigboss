<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\AppSetting;
use App\Models\BannedDevice;
use App\Models\Message;
use App\Models\Pronostic;
use App\Models\Transaction;
use App\Models\User;
use App\Models\VipFreeClaim;
use App\Models\VipSale;
use App\Models\VipSubscription;
use App\Services\BrevoAutomationService;
use App\Services\ExpoPushService;
use App\Services\SupportInbox;
use App\Services\TransactionDecision;
use App\Services\VipService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Mode administrateur de l'application (demande du fondateur, 2026-11-15) : le compte admin,
 * connecté dans l'app, répond aux clients (texte, vocal, photo), valide ou refuse les recharges
 * et retraits, et active des abonnements. Mêmes services que le site d'admin.
 */
class AdminAppController extends Controller
{
    public function summary(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'unread_messages' => Message::query()->where('sender', 'user')->where('is_read', false)->distinct('user_id')->count('user_id'),
            'pending_transactions' => Transaction::query()->whereIn('status', ['pending', 'processing'])->count(),
            'active_subscriptions' => VipSubscription::query()->active()->count(),
        ]);
    }

    /**
     * Tableau de bord complet des chiffres BIG BOSS (période : today, 7d, 30d, all).
     */
    public function dashboard(Request $request): JsonResponse
    {
        $period = (string) $request->input('period', '7d');
        if (! in_array($period, ['today', '7d', '30d', 'all'], true)) {
            $period = '7d';
        }

        $bizTz = 'Africa/Porto-Novo';
        $appTz = (string) config('app.timezone', 'UTC');
        $nowBiz = Carbon::now($bizTz);
        $nowDb = $nowBiz->copy()->timezone($appTz);

        $todayStartDb = $nowBiz->copy()->startOfDay()->timezone($appTz);
        $yesterdayStartDb = $nowBiz->copy()->subDay()->startOfDay()->timezone($appTz);

        $periodLabels = [
            'today' => 'Aujourd’hui',
            '7d' => '7 derniers jours',
            '30d' => '30 derniers jours',
            'all' => 'Depuis le début',
        ];

        $fromDb = match ($period) {
            'today' => $todayStartDb->copy(),
            '7d' => $nowBiz->copy()->subDays(6)->startOfDay()->timezone($appTz),
            '30d' => $nowBiz->copy()->subDays(29)->startOfDay()->timezone($appTz),
            default => null,
        };

        $prevFromDb = match ($period) {
            'today' => $yesterdayStartDb->copy(),
            '7d' => $nowBiz->copy()->subDays(13)->startOfDay()->timezone($appTz),
            '30d' => $nowBiz->copy()->subDays(59)->startOfDay()->timezone($appTz),
            default => null,
        };
        $prevToDb = $fromDb?->copy();

        $deltaPct = static function (float|int $current, ?float $previous): ?int {
            if ($previous === null || $previous <= 0) {
                return null;
            }

            return (int) round((($current - $previous) / $previous) * 100);
        };

        // --- 1. REVENUS VIP & PORTEFEUILLE ACTIF ---
        $hasVipSales = Schema::hasTable('vip_sales');
        $vipFcfa = 0;
        $vipPrevFcfa = $prevFromDb ? 0 : null;
        $vipSalesCount = 0;
        $vipFreeCount = 0;
        $bySourceMap = [
            VipSale::SOURCE_MAKETOU => ['count' => 0, 'amount' => 0],
            VipSale::SOURCE_WHATSAPP => ['count' => 0, 'amount' => 0],
            VipSale::SOURCE_MANUAL => ['count' => 0, 'amount' => 0],
            VipSale::SOURCE_FREE => ['count' => 0, 'amount' => 0],
        ];
        $salesByLevel = [];
        $recentVipSales = [];

        if ($hasVipSales) {
            $salesQuery = VipSale::query()->when($fromDb, fn ($q) => $q->where('sold_at', '>=', $fromDb));
            $sourceRows = (clone $salesQuery)
                ->selectRaw('source, COUNT(*) as cnt, COALESCE(SUM(amount), 0) as total')
                ->groupBy('source')
                ->get();

            foreach ($sourceRows as $row) {
                $src = (string) $row->source;
                $cnt = (int) $row->cnt;
                $amt = (int) $row->total;
                if (! isset($bySourceMap[$src])) {
                    $bySourceMap[$src] = ['count' => 0, 'amount' => 0];
                }
                $bySourceMap[$src]['count'] += $cnt;
                $bySourceMap[$src]['amount'] += $amt;

                if ($src === VipSale::SOURCE_FREE) {
                    $vipFreeCount += $cnt;
                } else {
                    $vipSalesCount += $cnt;
                    $vipFcfa += $amt;
                }
            }

            if ($prevFromDb && $prevToDb) {
                $vipPrevFcfa = (int) VipSale::query()
                    ->where('source', '!=', VipSale::SOURCE_FREE)
                    ->where('sold_at', '>=', $prevFromDb)
                    ->where('sold_at', '<', $prevToDb)
                    ->sum('amount');
            }

            $levelRows = (clone $salesQuery)
                ->where('source', '!=', VipSale::SOURCE_FREE)
                ->selectRaw('level, COUNT(*) as cnt, COALESCE(SUM(amount), 0) as total')
                ->groupBy('level')
                ->get();

            foreach ($levelRows as $row) {
                $salesByLevel[(string) $row->level] = [
                    'sales_count' => (int) $row->cnt,
                    'amount' => (int) $row->total,
                ];
            }

            $recentVipSales = VipSale::query()
                ->with('user:id,name,phone')
                ->orderByDesc('sold_at')
                ->orderByDesc('id')
                ->limit(15)
                ->get()
                ->map(fn (VipSale $sale) => [
                    'id' => $sale->id,
                    'user_name' => $sale->user?->name ?? 'Client',
                    'user_phone' => $sale->user?->phone,
                    'level' => $sale->level,
                    'level_name' => AppSetting::offerName($sale->level),
                    'source' => $sale->source,
                    'source_label' => VipSale::sourceLabel($sale->source),
                    'days' => (int) $sale->days,
                    'amount' => (int) $sale->amount,
                    'sold_at' => $sale->sold_at->toIso8601String(),
                ])
                ->values()
                ->all();
        }

        // Abonnements VIP actifs par niveau + valeur estimée du portefeuille actif
        $activeByLevelRows = VipSubscription::query()
            ->active()
            ->selectRaw('level, COUNT(*) as cnt')
            ->groupBy('level')
            ->pluck('cnt', 'level');

        $offers = AppSetting::vipOffers();
        $activeMrrEstimate = 0;
        $byOffer = [];
        foreach (AppSetting::VIP_LEVELS as $level) {
            $activeCnt = (int) ($activeByLevelRows[$level] ?? 0);
            $unitPrice = (int) ($offers[$level]['price'] ?? 0);
            $activeMrrEstimate += $activeCnt * $unitPrice;

            $byOffer[] = [
                'level' => $level,
                'name' => AppSetting::offerName($level),
                'active_count' => $activeCnt,
                'sales_count' => (int) ($salesByLevel[$level]['sales_count'] ?? 0),
                'amount' => (int) ($salesByLevel[$level]['amount'] ?? 0),
            ];
        }
        usort($byOffer, fn ($a, $b) => ($b['amount'] <=> $a['amount']) ?: ($b['active_count'] <=> $a['active_count']));

        $bySource = collect($bySourceMap)
            ->map(fn ($vals, $src) => [
                'source' => $src,
                'label' => VipSale::sourceLabel($src),
                'count' => (int) $vals['count'],
                'amount' => (int) $vals['amount'],
            ])
            ->values()
            ->all();

        // --- 2. UTILISATEURS, ACQUISITION & PUSH ---
        $baseUsers = User::query()->whereNull('account_deleted_at');
        $totalUsers = (clone $baseUsers)->count();
        $newInPeriod = (clone $baseUsers)->when($fromDb, fn ($q) => $q->where('created_at', '>=', $fromDb))->count();
        $newPrevPeriod = ($prevFromDb && $prevToDb)
            ? (clone $baseUsers)->where('created_at', '>=', $prevFromDb)->where('created_at', '<', $prevToDb)->count()
            : null;
        $usersToday = (clone $baseUsers)->where('created_at', '>=', $todayStartDb)->count();
        $usersYesterday = (clone $baseUsers)->where('created_at', '>=', $yesterdayStartDb)->where('created_at', '<', $todayStartDb)->count();

        $activeUsersCount = (clone $baseUsers)->where('is_active', true)->count();
        $pushReady = (clone $baseUsers)
            ->where('is_active', true)
            ->whereNotNull('fcm_token')
            ->where('fcm_token', 'like', 'ExponentPushToken[%')
            ->count();
        $bannedUsers = (clone $baseUsers)->where('is_active', false)->count();
        $activeVipUsers = VipSubscription::query()->active()->distinct('user_id')->count('user_id');
        $activeSubscriptions = VipSubscription::query()->active()->count();
        $expiringSoon = VipSubscription::query()
            ->where('ends_at', '>', $nowDb)
            ->where('ends_at', '<=', $nowDb->copy()->addDays(3))
            ->count();

        $countryRows = (clone $baseUsers)
            ->when($fromDb, fn ($q) => $q->where('created_at', '>=', $fromDb))
            ->selectRaw("COALESCE(NULLIF(country, ''), 'autre') as country_code, COUNT(*) as cnt")
            ->groupBy('country_code')
            ->orderByDesc('cnt')
            ->limit(6)
            ->get();
        $countryBase = max(1, $newInPeriod);
        $byCountry = $countryRows->map(fn ($row) => [
            'code' => (string) $row->country_code,
            'label' => User::COUNTRIES[(string) $row->country_code] ?? ucfirst((string) $row->country_code),
            'count' => (int) $row->cnt,
            'pct' => (int) round(((int) $row->cnt / $countryBase) * 100),
        ])->values()->all();

        $variantCounts = ['apk' => 0, 'play' => 0, 'ios' => 0];
        if (Schema::hasColumn('users', 'app_variant')) {
            $variantRows = (clone $baseUsers)
                ->selectRaw("COALESCE(NULLIF(app_variant, ''), 'apk') as variant, COUNT(*) as cnt")
                ->groupBy('variant')
                ->pluck('cnt', 'variant');
            $variantCounts = [
                'apk' => (int) ($variantRows['apk'] ?? 0),
                'play' => (int) ($variantRows['play'] ?? 0),
                'ios' => (int) ($variantRows['ios'] ?? 0),
            ];
        }

        // --- 3. OPÉRATIONS RECHARGES & RETRAITS ---
        $txBase = Transaction::query()->when($fromDb, fn ($q) => $q->where('created_at', '>=', $fromDb));
        $txStats = (clone $txBase)
            ->selectRaw("
                SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed_count,
                COALESCE(SUM(CASE WHEN status = 'completed' THEN amount ELSE 0 END), 0) as completed_volume,
                SUM(CASE WHEN status = 'completed' AND type = 'recharge' THEN 1 ELSE 0 END) as recharges_count,
                COALESCE(SUM(CASE WHEN status = 'completed' AND type = 'recharge' THEN amount ELSE 0 END), 0) as recharges_volume,
                SUM(CASE WHEN status = 'completed' AND type = 'retrait' THEN 1 ELSE 0 END) as retraits_count,
                COALESCE(SUM(CASE WHEN status = 'completed' AND type = 'retrait' THEN amount ELSE 0 END), 0) as retraits_volume,
                SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) as rejected_count
            ")
            ->first();

        $pendingTx = Transaction::query()
            ->whereIn('status', ['pending', 'processing'])
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(amount), 0) as total')
            ->first();

        $completedCount = (int) ($txStats->completed_count ?? 0);
        $rejectedCount = (int) ($txStats->rejected_count ?? 0);
        $rechargesFcfa = (int) round((float) ($txStats->recharges_volume ?? 0));
        $retraitsFcfa = (int) round((float) ($txStats->retraits_volume ?? 0));
        $processedCount = $completedCount + $rejectedCount;

        // --- 4. PRONOSTICS & SUPPORT ---
        $pronosticsToday = Pronostic::query()->where('published_at', '>=', $todayStartDb)->count();
        $pronosticsAwaiting = Pronostic::query()->whereNull('result_status')->count();
        $settledBase = Pronostic::query()
            ->whereIn('result_status', ['won', 'lost'])
            ->when($fromDb, fn ($q) => $q->where('published_at', '>=', $fromDb));
        $settledCount = (clone $settledBase)->count();
        $wonCount = (clone $settledBase)->where('result_status', 'won')->count();
        $lostCount = max(0, $settledCount - $wonCount);

        $unreadConversations = Message::query()
            ->where('sender', 'user')
            ->where('is_read', false)
            ->distinct('user_id')
            ->count('user_id');

        $pendingFreeClaims = Schema::hasTable('vip_free_claims')
            ? VipFreeClaim::query()->where('status', VipFreeClaim::STATUS_PENDING)->count()
            : 0;

        // --- 5. SÉRIE JOURNALIÈRE (7 DERNIERS JOURS, HEURE DU BÉNIN) ---
        $dayShort = [1 => 'Lun', 2 => 'Mar', 3 => 'Mer', 4 => 'Jeu', 5 => 'Ven', 6 => 'Sam', 7 => 'Dim'];
        $seriesStartBiz = $nowBiz->copy()->subDays(6)->startOfDay();
        $seriesStartDb = $seriesStartBiz->copy()->timezone($appTz);

        $dailyBuckets = [];
        for ($i = 0; $i < 7; $i++) {
            $d = $seriesStartBiz->copy()->addDays($i);
            $key = $d->toDateString();
            $dailyBuckets[$key] = [
                'date' => $key,
                'label' => $dayShort[(int) $d->isoWeekday()] ?? $d->format('d/m'),
                'day_num' => $d->format('d/m'),
                'vip_fcfa' => 0,
                'vip_count' => 0,
                'new_users' => 0,
                'transactions_fcfa' => 0,
            ];
        }

        $recentUsersForSeries = User::query()
            ->whereNull('account_deleted_at')
            ->where('created_at', '>=', $seriesStartDb)
            ->get(['created_at']);
        foreach ($recentUsersForSeries as $u) {
            $key = $u->created_at->copy()->timezone($bizTz)->toDateString();
            if (isset($dailyBuckets[$key])) {
                $dailyBuckets[$key]['new_users']++;
            }
        }

        if ($hasVipSales) {
            $recentSalesForSeries = VipSale::query()
                ->where('source', '!=', VipSale::SOURCE_FREE)
                ->where('sold_at', '>=', $seriesStartDb)
                ->get(['sold_at', 'amount']);
            foreach ($recentSalesForSeries as $s) {
                $key = $s->sold_at->copy()->timezone($bizTz)->toDateString();
                if (isset($dailyBuckets[$key])) {
                    $dailyBuckets[$key]['vip_fcfa'] += (int) $s->amount;
                    $dailyBuckets[$key]['vip_count']++;
                }
            }
        }

        $recentTxForSeries = Transaction::query()
            ->where('status', 'completed')
            ->where('created_at', '>=', $seriesStartDb)
            ->get(['created_at', 'amount']);
        foreach ($recentTxForSeries as $t) {
            $key = $t->created_at->copy()->timezone($bizTz)->toDateString();
            if (isset($dailyBuckets[$key])) {
                $dailyBuckets[$key]['transactions_fcfa'] += (int) round((float) $t->amount);
            }
        }

        return response()->json([
            'success' => true,
            'period' => $period,
            'period_label' => $periodLabels[$period],
            'generated_at' => $nowBiz->toIso8601String(),
            'revenue' => [
                'vip_fcfa' => $vipFcfa,
                'vip_prev_fcfa' => $vipPrevFcfa,
                'vip_delta_pct' => $deltaPct($vipFcfa, $vipPrevFcfa),
                'vip_sales_count' => $vipSalesCount,
                'vip_free_count' => $vipFreeCount,
                'avg_basket_fcfa' => $vipSalesCount > 0 ? (int) round($vipFcfa / $vipSalesCount) : 0,
                'active_portfolio_fcfa' => $activeMrrEstimate,
                'by_source' => $bySource,
                'by_offer' => $byOffer,
            ],
            'users' => [
                'total' => $totalUsers,
                'new_in_period' => $newInPeriod,
                'new_prev_period' => $newPrevPeriod,
                'new_delta_pct' => $deltaPct($newInPeriod, $newPrevPeriod),
                'today' => $usersToday,
                'yesterday' => $usersYesterday,
                'push_ready' => $pushReady,
                'push_rate_pct' => $activeUsersCount > 0 ? (int) round(($pushReady / $activeUsersCount) * 100) : 0,
                'active_vip_users' => $activeVipUsers,
                'active_subscriptions' => $activeSubscriptions,
                'expiring_soon' => $expiringSoon,
                'vip_conversion_pct' => $totalUsers > 0 ? round(($activeVipUsers / $totalUsers) * 100, 1) : 0,
                'banned' => $bannedUsers,
                'by_country' => $byCountry,
                'by_variant' => $variantCounts,
            ],
            'transactions' => [
                'completed_volume_fcfa' => (int) round((float) ($txStats->completed_volume ?? 0)),
                'completed_count' => $completedCount,
                'recharges_count' => (int) ($txStats->recharges_count ?? 0),
                'recharges_fcfa' => $rechargesFcfa,
                'retraits_count' => (int) ($txStats->retraits_count ?? 0),
                'retraits_fcfa' => $retraitsFcfa,
                'net_flow_fcfa' => $rechargesFcfa - $retraitsFcfa,
                'rejected_count' => $rejectedCount,
                'pending_count' => (int) ($pendingTx->cnt ?? 0),
                'pending_fcfa' => (int) round((float) ($pendingTx->total ?? 0)),
                'approval_rate_pct' => $processedCount > 0 ? (int) round(($completedCount / $processedCount) * 100) : null,
            ],
            'pronostics' => [
                'today' => $pronosticsToday,
                'settled' => $settledCount,
                'won' => $wonCount,
                'lost' => $lostCount,
                'win_rate_pct' => $settledCount > 0 ? (int) round(($wonCount / $settledCount) * 100) : null,
                'awaiting' => $pronosticsAwaiting,
            ],
            'support' => [
                'unread_conversations' => $unreadConversations,
                'pending_vip_free_claims' => $pendingFreeClaims,
            ],
            'daily_series' => array_values($dailyBuckets),
            'recent_vip_sales' => $recentVipSales,
        ]);
    }

    public function conversations(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));

        $threads = Message::query()
            ->selectRaw("user_id, MAX(id) as last_id, SUM(CASE WHEN sender = 'user' AND is_read = 0 THEN 1 ELSE 0 END) as unread")
            ->when($search !== '', fn ($query) => $query->whereHas('user', fn ($user) => $user
                ->where('name', 'like', '%' . $search . '%')
                ->orWhere('email', 'like', '%' . $search . '%')
                ->orWhere('phone', 'like', '%' . $search . '%')))
            ->groupBy('user_id')
            ->orderByDesc('last_id')
            ->limit(100)
            ->get();

        $last = Message::with('user:id,name,phone')->whereIn('id', $threads->pluck('last_id'))->get()->keyBy('id');

        $items = $threads
            ->map(function ($thread) use ($last) {
                $message = $last->get($thread->last_id);

                return $message ? [
                    'user_id' => (int) $thread->user_id,
                    'name' => $message->user?->name ?? 'Utilisateur supprimé',
                    'phone' => $message->user?->phone,
                    'preview' => ($message->sender === 'admin' ? 'Vous : ' : '') . $message->content,
                    'at' => $message->created_at->toIso8601String(),
                    'unread' => (int) $thread->unread,
                ] : null;
            })
            ->filter()
            ->sortByDesc(fn ($item) => [$item['unread'] > 0, $item['at']])
            ->values();

        return response()->json(['success' => true, 'conversations' => $items]);
    }

    public function conversation(int $userId): JsonResponse
    {
        $user = User::query()->findOrFail($userId);

        $messages = Message::query()
            ->with(['audio:id,message_id', 'image:id,message_id'])
            ->where('user_id', $user->id)
            ->orderBy('created_at')
            ->get();

        Message::query()->where('user_id', $user->id)->where('sender', 'user')->where('is_read', false)->update(['is_read' => true]);

        return response()->json([
            'success' => true,
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'phone' => $user->phone,
                'email' => $user->email,
                'subscriptions' => $user->vipSubscriptions()->active()->get()->map(fn ($subscription) => [
                    'level' => $subscription->level,
                    'name' => AppSetting::offerName($subscription->level),
                    'ends_at' => $subscription->ends_at->toIso8601String(),
                ])->values(),
            ],
            'messages' => $messages->map(fn (Message $message) => $message->toAppArray())->values(),
        ]);
    }

    public function reply(Request $request, int $userId, SupportInbox $inbox): JsonResponse
    {
        $validated = $request->validate(MessageController::mediaRules());
        $user = User::query()->findOrFail($userId);

        [$message, $pushError] = $inbox->reply(
            $user,
            (string) ($validated['content'] ?? ''),
            $request->file('audio'),
            isset($validated['duration']) ? (int) $validated['duration'] : null,
            $request->file('image'),
        );

        return response()->json([
            'success' => true,
            'message' => $message->load(['audio:id,message_id', 'image:id,message_id'])->toAppArray(),
            'push' => $pushError,
        ], 201);
    }

    public function transactions(Request $request): JsonResponse
    {
        $pendingOnly = $request->input('status', 'pending') === 'pending';

        $transactions = Transaction::query()
            ->with('user:id,name,phone')
            ->when($pendingOnly, fn ($query) => $query->whereIn('status', ['pending', 'processing']))
            ->latest('id')
            ->limit($pendingOnly ? 100 : 50)
            ->get()
            ->map(fn (Transaction $transaction) => [
                'id' => $transaction->id,
                'type' => $transaction->type,
                'status' => $transaction->status,
                'amount' => (float) $transaction->amount,
                'platform' => $transaction->platform,
                'player_id' => $transaction->player_id,
                'operator' => $transaction->operator,
                'mobile_money_number' => $transaction->mobile_money_number,
                'reference_code' => $transaction->reference_code,
                'withdrawal_code' => $transaction->withdrawal_code,
                'rejection_reason' => $transaction->rejection_reason,
                'created_at' => $transaction->created_at->toIso8601String(),
                'user' => ['id' => $transaction->user?->id, 'name' => $transaction->user?->name, 'phone' => $transaction->user?->phone],
            ]);

        return response()->json(['success' => true, 'transactions' => $transactions]);
    }

    public function approve(int $id, TransactionDecision $decision): JsonResponse
    {
        try {
            $transaction = $decision->approve(Transaction::with('user')->findOrFail($id));
        } catch (RuntimeException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
        }

        return response()->json(['success' => true, 'status' => $transaction->status]);
    }

    public function reject(Request $request, int $id, TransactionDecision $decision): JsonResponse
    {
        $validated = $request->validate(['rejection_reason' => ['nullable', 'string', 'max:1000']]);

        try {
            $transaction = $decision->reject(Transaction::with('user')->findOrFail($id), $validated['rejection_reason'] ?? null);
        } catch (RuntimeException $exception) {
            return response()->json(['success' => false, 'message' => $exception->getMessage()], 422);
        }

        return response()->json(['success' => true, 'status' => $transaction->status]);
    }

    public function users(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));
        $page = max(1, (int) $request->input('page', 1));
        $perPage = 80;
        $totalUsers = User::query()->whereNull('account_deleted_at')->count();
        $pushReadyUsers = User::query()
            ->whereNull('account_deleted_at')
            ->where('is_active', true)
            ->whereNotNull('fcm_token')
            ->where('fcm_token', 'like', 'ExponentPushToken[%')
            ->count();
        $activeVipUsers = VipSubscription::query()->active()->distinct('user_id')->count('user_id');
        $bannedUsers = User::query()->whereNull('account_deleted_at')->where('is_active', false)->count();
        $hasMore = false;
        $userCols = ['id', 'name', 'email', 'phone', 'fcm_token', 'device_id', 'is_active', 'banned_at', 'ban_reason', 'created_at'];

        if (mb_strlen($search) >= 2) {
            $users = User::query()
                ->whereNull('account_deleted_at')
                ->where(fn ($query) => $query
                    ->where('name', 'like', '%' . $search . '%')
                    ->orWhere('email', 'like', '%' . $search . '%')
                    ->orWhere('phone', 'like', '%' . $search . '%'))
                ->latest('id')
                ->limit(40)
                ->get($userCols);

            // Numéro : comparaison chiffre à chiffre (saisis avec espaces, « + », tirets…).
            $digits = preg_replace('/\D+/', '', $search);

            if (strlen($digits) >= 4) {
                $byPhone = User::query()
                    ->whereNull('account_deleted_at')
                    ->whereNotNull('phone')
                    ->get($userCols)
                    ->filter(fn (User $user) => str_contains(preg_replace('/\D+/', '', (string) $user->phone), $digits));
                $users = $users->merge($byPhone)->unique('id')->take(40)->values();
            }
        } else {
            $batch = User::query()
                ->whereNull('account_deleted_at')
                ->latest('id')
                ->skip(($page - 1) * $perPage)
                ->take($perPage + 1)
                ->get($userCols);
            $hasMore = $batch->count() > $perPage;
            $users = $batch->take($perPage)->values();
        }

        $vipsByUser = VipSubscription::query()
            ->active()
            ->whereIn('user_id', $users->pluck('id'))
            ->get(['user_id', 'level'])
            ->groupBy('user_id')
            ->map(fn ($group) => $group->pluck('level')->map(fn ($lvl) => AppSetting::offerName($lvl))->values()->all());

        return response()->json([
            'success' => true,
            'total_users' => $totalUsers,
            'push_ready_users' => $pushReadyUsers,
            'active_vip_users' => $activeVipUsers,
            'banned_users' => $bannedUsers,
            'page' => $page,
            'has_more' => $hasMore,
            'users' => $users->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'is_active' => (bool) $user->is_active,
                'is_admin' => (bool) $user->is_admin,
                'banned_at' => $user->banned_at?->toIso8601String(),
                'ban_reason' => $user->ban_reason,
                'has_push' => str_starts_with((string) $user->fcm_token, 'ExponentPushToken['),
                'created_at' => $user->created_at?->toIso8601String(),
                'active_vips' => $vipsByUser->get($user->id, []),
            ])->values(),
        ]);
    }

    /**
     * Bannit un utilisateur, coupe ses sessions et interdit toute nouvelle inscription depuis son téléphone/numéro.
     */
    public function banUser(int $id, Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $user = User::query()->whereNull('account_deleted_at')->findOrFail($id);

        if ($user->is_admin || $user->id === $request->user()->id) {
            return response()->json([
                'success' => false,
                'message' => 'Impossible de bannir un compte administrateur.',
            ], 422);
        }

        BannedDevice::banUser($user, $request->user(), $validated['reason'] ?? null);

        return response()->json([
            'success' => true,
            'message' => "{$user->name} a été banni. Son compte et son téléphone sont bloqués.",
            'user_id' => $user->id,
            'is_active' => false,
        ]);
    }

    /**
     * Lève le bannissement d'un utilisateur et débloque son appareil/numéro.
     */
    public function unbanUser(int $id): JsonResponse
    {
        $user = User::query()->whereNull('account_deleted_at')->findOrFail($id);
        BannedDevice::unbanUser($user);

        return response()->json([
            'success' => true,
            'message' => "{$user->name} a été débanni.",
            'user_id' => $user->id,
            'is_active' => true,
        ]);
    }

    /**
     * Liste de tous les abonnements VIP actifs (qui a activé quel VIP, fin, jours restants).
     */
    public function vipSubscriptions(): JsonResponse
    {
        $items = VipSubscription::query()
            ->active()
            ->with('user:id,name,email,phone')
            ->orderBy('ends_at')
            ->get()
            ->map(fn (VipSubscription $sub) => [
                'id' => $sub->id,
                'user_id' => $sub->user_id,
                'user_name' => $sub->user?->name ?? 'Utilisateur supprimé',
                'user_email' => $sub->user?->email ?? '',
                'user_phone' => $sub->user?->phone,
                'level' => $sub->level,
                'level_name' => AppSetting::offerName($sub->level),
                'starts_at' => $sub->starts_at?->toIso8601String(),
                'ends_at' => $sub->ends_at->toIso8601String(),
                'days_left' => max(0, (int) now()->diffInDays($sub->ends_at, false)),
            ])
            ->values();

        return response()->json([
            'success' => true,
            'total' => $items->count(),
            'subscriptions' => $items,
        ]);
    }

    public function cancelSubscription(int $id, VipService $vip): JsonResponse
    {
        $subscription = VipSubscription::query()->findOrFail($id);
        $vip->cancel($subscription);

        return response()->json(['success' => true, 'message' => 'Abonnement arrêté.']);
    }

    /**
     * Active un abonnement VIP par user_id OU directement par adresse e-mail du client.
     */
    public function grant(Request $request, VipService $vip): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'email' => ['required_without:user_id', 'nullable', 'email', 'max:255'],
            'level' => ['required', Rule::in(AppSetting::VIP_LEVELS)],
            'days' => ['required', 'integer', 'min:1', 'max:366'],
            'amount' => ['nullable', 'integer', 'min:0', 'max:5000000'],
        ], [
            'email.required_without' => 'Indiquez l’e-mail du client ou sélectionnez un compte.',
            'email.email' => 'Adresse e-mail invalide.',
        ]);

        if (! empty($validated['user_id'])) {
            $user = User::query()->findOrFail((int) $validated['user_id']);
        } else {
            $needle = mb_strtolower(trim((string) $validated['email']));
            $user = User::query()
                ->whereNull('account_deleted_at')
                ->whereRaw('LOWER(email) = ?', [$needle])
                ->first();

            if (! $user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Aucun compte trouvé avec l’adresse e-mail : ' . $validated['email'],
                ], 422);
            }
        }

        $subscription = $vip->grantManual(
            $user->id,
            $validated['level'],
            (int) $validated['days'],
            array_key_exists('amount', $validated) && $validated['amount'] !== null ? (int) $validated['amount'] : null,
            $request->user()?->id,
        );

        return response()->json([
            'success' => true,
            'user_name' => $user->name,
            'message' => AppSetting::offerName($subscription->level) . ' activé pour ' . $user->name . ' jusqu’au '
                . $subscription->ends_at->timezone(config('app.timezone'))->format('d/m/Y') . '.',
        ]);
    }

    /**
     * Envoie une notification push (titre + message) à tous les utilisateurs actifs ou aux VIP.
     */
    public function broadcastPush(Request $request, ExpoPushService $push): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:120'],
            'body' => ['required', 'string', 'min:2', 'max:500'],
            'target' => ['nullable', 'in:all,vip'],
        ]);

        $title = trim($validated['title']);
        $body = trim($validated['body']);
        $target = $validated['target'] ?? 'all';
        $data = ['type' => 'announcement'];

        if ($target === 'vip') {
            $vipUserIds = VipSubscription::query()->active()->select('user_id');
            $sent = $push->sendToUsers(
                User::query()->whereNull('account_deleted_at')->where('is_active', true)->whereIn('id', $vipUserIds),
                $title,
                $body,
                $data,
            );
        } else {
            $sent = $push->sendToUsers(
                User::query()->whereNull('account_deleted_at'),
                $title,
                $body,
                $data,
            );
        }

        return response()->json([
            'success' => true,
            'sent' => $sent,
            'message' => $sent > 0
                ? "Notification envoyée à {$sent} appareil" . ($sent > 1 ? 's' : '') . '.'
                : 'Aucun appareil avec notifications activées trouvé pour cette cible.',
        ]);
    }

    /**
     * Envoie une campagne e-mail via Brevo à tous les utilisateurs, aux VIP ou aux non-VIP.
     */
    public function broadcastEmail(Request $request, BrevoAutomationService $brevo): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', 'min:2', 'max:140'],
            'body' => ['required', 'string', 'min:4', 'max:3000'],
            'target' => ['nullable', 'in:all,vip,non_vip'],
        ]);

        $result = $brevo->broadcastEmail(
            trim($validated['subject']),
            trim($validated['body']),
            $validated['target'] ?? 'all',
        );

        return response()->json([
            'success' => true,
            'sent' => $result['sent'],
            'skipped' => $result['skipped'],
            'message' => $result['sent'] > 0
                ? "E-mail Brevo envoyé à {$result['sent']} utilisateur" . ($result['sent'] > 1 ? 's' : '') . '.'
                : 'Aucun utilisateur joignable trouvé pour cette cible.',
        ]);
    }

    /**
     * Offres et durées proposées dans le formulaire d'activation de l'app.
     */
    public function vipOptions(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'levels' => collect(AppSetting::VIP_LEVELS)->map(fn ($level) => ['level' => $level, 'name' => AppSetting::offerName($level)])->values(),
            'durations' => collect(VipService::MANUAL_DURATIONS)->map(fn ($label, $days) => ['days' => $days, 'label' => $label])->values(),
        ]);
    }

    /**
     * Tarifs VIP actuels (semaine et mois, en FCFA) pour chaque offre.
     */
    public function vipPrices(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'prices' => $this->formatVipPrices(),
        ]);
    }

    /**
     * Met à jour les prix VIP semaine (7 jours) et mois (30 jours) depuis l'app admin.
     */
    public function updateVipPrices(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'prices' => ['required', 'array', 'min:1'],
            'prices.*.level' => ['required', 'string', Rule::in(AppSetting::VIP_LEVELS)],
            'prices.*.price' => ['nullable', 'integer', 'min:0', 'max:5000000'],
            'prices.*.price_week' => ['nullable', 'integer', 'min:0', 'max:5000000'],
        ]);

        foreach ($validated['prices'] as $row) {
            $level = $row['level'];
            $offerName = AppSetting::offerName($level);
            $prefix = 'vip_' . strtolower($level);

            if (array_key_exists('price', $row)) {
                $monthVal = ($row['price'] !== null && (int) $row['price'] > 0) ? (string) (int) $row['price'] : '';
                AppSetting::query()->updateOrCreate(
                    ['key' => $prefix . '_price'],
                    [
                        'group' => 'vip',
                        'label' => "Prix de {$offerName} (FCFA)",
                        'type' => 'text',
                        'value' => $monthVal,
                    ],
                );
                cache()->forget('app_setting_' . $prefix . '_price');
            }

            if (array_key_exists('price_week', $row)) {
                $weekVal = ($row['price_week'] !== null && (int) $row['price_week'] > 0) ? (string) (int) $row['price_week'] : '';
                AppSetting::query()->updateOrCreate(
                    ['key' => $prefix . '_price_week'],
                    [
                        'group' => 'vip',
                        'label' => "Prix de {$offerName} à la semaine (FCFA)",
                        'type' => 'text',
                        'value' => $weekVal,
                    ],
                );
                cache()->forget('app_setting_' . $prefix . '_price_week');
            }
        }

        return response()->json([
            'success' => true,
            'prices' => $this->formatVipPrices(),
            'message' => 'Tarifs VIP mis à jour.',
        ]);
    }

    /**
     * @return array<int, array{level: string, name: string, price: ?int, price_week: ?int}>
     */
    private function formatVipPrices(): array
    {
        $offers = AppSetting::vipOffers();

        return collect(AppSetting::VIP_LEVELS)
            ->map(fn (string $level) => [
                'level' => $level,
                'name' => AppSetting::offerName($level),
                'price' => $offers[$level]['price'] ?? null,
                'price_week' => $offers[$level]['price_week'] ?? null,
            ])
            ->values()
            ->all();
    }
}
