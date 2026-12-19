<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Throwable;

class AppSetting extends Model
{
    protected $fillable = [
        'group',
        'key',
        'label',
        'value',
        'type',
    ];

    // Coupons VIP payants : leur contenu n'est jamais envoyé à l'application (voir PronosticController).
    // Un seul niveau gratuit (Starter).
    // - Parieurs VIP : Bronze, Silver, Gold, Platinum (combinés 2→5 événements)
    // - Score : Score exact (abonnement à part, voir ExactScoreGenerator)
    // - Marchés spécialisés : GrossesCotes (~30/50/60), Cartons (cartons jaunes ~2.00), Buteurs
    // - Complet : Pack « Accès VIP complet » (un seul paiement qui débloque TOUTES les catégories VIP)
    public const ALL_VIP_LEVEL = 'Complet';

    // Promo Black Friday prolongée automatiquement jusqu'au 5 janv. 2027 à 23h59.
    public const BLACK_FRIDAY_ENDS_AT = '2027-01-05 23:59:59';

    public const BLACK_FRIDAY_SINGLE_PRICE = 2500;

    public const BLACK_FRIDAY_PACK_PRICE = 5000;

    public const SPECIAL_LEVELS = ['GrossesCotes', 'Cartons', 'Buteurs'];

    public const VIP_LEVELS = [
        'Bronze',
        'Silver',
        'Gold',
        'Platinum',
        'Score',
        'GrossesCotes',
        'Cartons',
        'Buteurs',
        self::ALL_VIP_LEVEL,
    ];

    /**
     * Assistant IA (LUC) dans le support. Coupé par défaut depuis le 2026-11-11 (décision du
     * fondateur) : les clients écrivent directement à un conseiller humain.
     */
    public static function assistantEnabled(): bool
    {
        return strtolower(trim((string) self::value('assistant_enabled', 'non'))) === 'oui';
    }

    /**
     * Nom affiché d'une offre payante : « VIP Gold », « Score exact », « VIP Grosses cotes »,
     * « VIP Cartons », « VIP Buteurs », ou « Accès VIP complet ».
     */
    public static function offerName(string $level): string
    {
        return match ($level) {
            'Score' => 'Score exact',
            'GrossesCotes' => 'VIP Grosses cotes',
            'Cartons' => 'VIP Cartons',
            'Buteurs' => 'VIP Buteurs',
            self::ALL_VIP_LEVEL => 'Accès VIP complet',
            default => 'VIP ' . $level,
        };
    }

    public static function value(string $key, ?string $default = null): ?string
    {
        try {
            return cache()->rememberForever(
                'app_setting_' . $key,
                fn () => self::query()->where('key', $key)->value('value') ?? $default,
            );
        } catch (Throwable) {
            return $default;
        }
    }

    public static function setValue(string $key, ?string $value): void
    {
        self::query()->where('key', $key)->update(['value' => $value]);
        cache()->forget('app_setting_' . $key);
    }

    public static function grouped(): Collection
    {
        $order = ['brand', 'app', 'mobile_money', 'retrait', 'vip', 'payment', 'assistant', 'ia', 'videos', 'whatsapp', 'general', 'community'];

        return self::query()
            ->where('group', '!=', 'system')
            ->orderBy('id')
            ->get()
            ->sortBy(function (AppSetting $setting) use ($order) {
                $position = array_search($setting->group, $order, true);

                return $position === false ? count($order) : $position;
            })
            ->groupBy('group');
    }

    /**
     * Numéros de dépôt du Bénin (Admin > Dépôts Mobile Money) : ce que lisent les anciennes
     * versions de l'application, qui ne connaissent pas les numéros par pays.
     *
     * @return array<int, array<string, string>>
     */
    public static function depositOperators(): array
    {
        return DepositNumber::forCountry('benin');
    }

    /**
     * Promo Black Friday (5 jours) : tout le VIP à 5 000 FCFA, chaque VIP individuel à 2 500 FCFA.
     * Disparaît automatiquement dès que la date de fin est dépassée.
     *
     * @return array{active: bool, label: string, ends_at: string, single_price: int, pack_price: int, pack_regular_price: ?int, max_discount_percent: int}
     */
    public static function blackFriday(): array
    {
        $tz = config('app.timezone', 'Africa/Porto-Novo');
        $configuredEnd = trim((string) self::value('black_friday_ends_at'));
        $rawEnd = $configuredEnd !== ''
            ? $configuredEnd
            : (app()->runningUnitTests() ? '' : self::BLACK_FRIDAY_ENDS_AT);

        if ($rawEnd === '') {
            return [
                'active' => false,
                'label' => 'BLACK FRIDAY',
                'ends_at' => Carbon::parse(self::BLACK_FRIDAY_ENDS_AT, $tz)->toIso8601String(),
                'single_price' => self::BLACK_FRIDAY_SINGLE_PRICE,
                'pack_price' => self::BLACK_FRIDAY_PACK_PRICE,
                'pack_regular_price' => null,
                'max_discount_percent' => 0,
            ];
        }

        $endsAt = Carbon::parse($rawEnd, $tz);
        $active = now($tz)->lessThanOrEqualTo($endsAt);

        $singlePrice = (int) preg_replace('/\D+/', '', (string) self::value('black_friday_single_price')) ?: self::BLACK_FRIDAY_SINGLE_PRICE;
        $packPrice = (int) preg_replace('/\D+/', '', (string) self::value('black_friday_pack_price')) ?: self::BLACK_FRIDAY_PACK_PRICE;

        $packRegular = (int) preg_replace('/\D+/', '', (string) self::value('vip_' . strtolower(self::ALL_VIP_LEVEL) . '_price'));
        $maxDiscount = $packRegular > $packPrice
            ? (int) round((($packRegular - $packPrice) / $packRegular) * 100)
            : 0;

        foreach (self::VIP_LEVELS as $level) {
            if ($level === self::ALL_VIP_LEVEL) {
                continue;
            }
            $reg = (int) preg_replace('/\D+/', '', (string) self::value('vip_' . strtolower($level) . '_price'));
            if ($reg > $singlePrice) {
                $maxDiscount = max($maxDiscount, (int) round((($reg - $singlePrice) / $reg) * 100));
            }
        }

        return [
            'active' => $active,
            'label' => 'BLACK FRIDAY',
            'ends_at' => $endsAt->toIso8601String(),
            'single_price' => $singlePrice,
            'pack_price' => $packPrice,
            'pack_regular_price' => $packRegular > 0 ? $packRegular : null,
            'max_discount_percent' => $maxDiscount,
        ];
    }

    /**
     * @return array<string, array{price: ?int, regular_price: ?int, discount_percent: ?int, price_week: ?int, details: ?string}>
     */
    public static function vipOffers(): array
    {
        $offers = [];
        $bf = self::blackFriday();

        foreach (self::VIP_LEVELS as $level) {
            $key = 'vip_' . strtolower($level);
            $regularPrice = (int) preg_replace('/\D+/', '', (string) self::value($key . '_price'));
            $priceWeek = (int) preg_replace('/\D+/', '', (string) self::value($key . '_price_week'));

            $effectivePrice = $regularPrice > 0 ? $regularPrice : null;
            $shownRegular = null;
            $discountPercent = null;

            if ($bf['active']) {
                $promo = $level === self::ALL_VIP_LEVEL ? $bf['pack_price'] : $bf['single_price'];
                $effectivePrice = $promo;
                if ($regularPrice > $promo) {
                    $shownRegular = $regularPrice;
                    $discountPercent = (int) round((($regularPrice - $promo) / $regularPrice) * 100);
                }
                // Ne pas proposer un tarif semaine plus cher que le mois promo Black Friday.
                if ($priceWeek >= $promo) {
                    $priceWeek = 0;
                }
            }

            $offers[$level] = [
                'price' => $effectivePrice,
                'regular_price' => $shownRegular,
                'discount_percent' => $discountPercent,
                // Abonnement à la semaine (facultatif) : essai payant moins engageant que le mois.
                'price_week' => $priceWeek > 0 ? $priceWeek : null,
                'details' => trim((string) self::value($key . '_details')) ?: null,
            ];
        }

        return $offers;
    }

    public static function publicPayload(): array
    {
        return [
            // Marque : nom affiché, logo et palette de couleurs, choisis dans Admin > Marque & couleurs.
            // L'application mobile les applique à chaud (nom, thème) ; défaut si rien n'est réglé.
            'branding' => [
                'app_name' => trim((string) self::value('brand_app_name')) ?: 'BIG BOSS',
                'logo_url' => trim((string) self::value('brand_logo_url')) ?: null,
                'palette' => \App\Support\BrandPalettes::resolve(self::value('brand_palette')),
            ],
            'mobile_money_operators' => self::depositOperators(),
            // Numéros de dépôt de chaque pays : l'application affiche ceux du pays du client.
            'deposit_operators' => DepositNumber::byCountry(),
            // Adresse à choisir sur 1xBet / Melbet pour un retrait « Espèces » : ville et rue (« point »).
            'retrait' => [
                'ville' => trim((string) self::value('retrait_ville')) ?: null,
                'point' => trim((string) self::value('retrait_point')) ?: null,
            ],
            // Vidéos tutoriels verticales, gérées dans Admin > Vidéos.
            'videos' => [
                'recharge' => self::value('video_recharge_url') ?: null,
                'retrait' => self::value('video_retrait_url') ?: null,
            ],
            // Accès aux coupons VIP : prix et détails par niveau, et numéro WhatsApp (chiffres
            // seulement, indicatif compris) pour le lien wa.me avec le message pré-écrit.
            'vip' => [
                'whatsapp' => preg_replace('/\D+/', '', (string) self::value('vip_whatsapp_number')) ?: null,
                'black_friday' => self::blackFriday(),
                'offers' => self::vipOffers(),
                // Coupons VIP gagnés sur les 30 derniers jours, par niveau (argument de vente).
                'stats' => app(\App\Services\VipService::class)->stats(),
            ],
            'community_links' => self::communityLinks(),
            // Support : false = pas d'assistant IA, l'onglet Support ouvre directement le conseiller.
            'assistant_enabled' => self::assistantEnabled(),
            // Messages vocaux au support : durée maximale (secondes) et conservation (jours).
            'voice_messages' => ['max_seconds' => MessageAudio::MAX_SECONDS, 'retention_days' => MessageAudio::RETENTION_DAYS],
            // Heures de publication du jour (heure du Bénin, « HH:MM ») par niveau, Score exact et marchés spécialisés compris :
            // l'app affiche « Prochains coupons : Platinum à 14:00 » au lieu d'un vieux coupon de la veille.
            'pronostic_schedule' => [
                ...\App\Support\PronosticRules::schedule(),
                \App\Services\ExactScoreGenerator::LEVEL => \App\Console\Commands\GenerateExactScores::schedule(),
                \App\Services\SpecialMarketsGenerator::LEVEL_GROSSES_COTES => \App\Console\Commands\GenerateSpecialMarkets::schedule(),
                \App\Services\SpecialMarketsGenerator::LEVEL_CARTONS => \App\Console\Commands\GenerateSpecialMarkets::schedule(),
                \App\Services\SpecialMarketsGenerator::LEVEL_BUTEURS => \App\Console\Commands\GenerateSpecialMarkets::schedule(),
            ],
        ];
    }

    /**
     * Canaux officiels (Admin > Paramètres > Communautés), affichés dans l'application et sur le site.
     *
     * @return array<string, ?string>
     */
    public static function communityLinks(): array
    {
        // Aucun lien par défaut : ceux hérités du fork pointaient vers les pages de Binho Flash.
        // Un réseau sans lien saisi dans l'admin n'est simplement pas affiché.
        return [
            'telegram' => self::value('telegram_url', ''),
            'whatsapp' => self::value('whatsapp_channel_url', ''),
            'facebook' => self::value('facebook_url', ''),
            'tiktok' => self::value('tiktok_url', ''),
            'instagram' => self::value('instagram_url', ''),
        ];
    }
}
