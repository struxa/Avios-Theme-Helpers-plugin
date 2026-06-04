<?php

declare(strict_types=1);

namespace AviosThemeHelpersPlugin;

use App\Access\PermissionService;
use App\CmsUserRepository;
use App\Content\ContentEntryRepository;
use App\Content\ContentEntryValueRepository;
use App\Content\ContentFieldRepository;
use App\Content\ContentTypeRepository;
use App\Media\MediaUrlHelper;
use App\Plugin\PluginBootContext;
use App\Plugin\PluginServiceProviderInterface;
use Twig\TwigFunction;

/**
 * Theme-side Twig helpers for the FL350 / avios theme.
 *
 * Lives in a plugin (not bootstrap/web_app.php) so a Struxa self-update never
 * needs to touch core to keep these wired up.
 *
 * Registers:
 *   - `content_entries(typeSlug, limit)` — pull published entries of a content
 *     type with all custom field values keyed by field_key.
 *   - `is_cms_admin()` — true when the current viewer has CMS admin access
 *     (active cms_users row + `access_admin` permission). Used by the topbar
 *     user-menu to surface an "Admin" link for staff.
 *   - `airport(iata)` — return the airport record for a given IATA code from
 *     `themes/avios/assets/data/airports.json` (or `null` if unknown). Used
 *     by the destination detail page to render a map + a "trip at a glance"
 *     card without making the client fetch the whole catalogue for one entry.
 *   - `haversine_km(lat1, lng1, lat2, lng2)` — great-circle distance in km.
 *     Used to surface "X km from LHR" on the destination detail page.
 */
final class AviosThemeHelpersServiceProvider implements PluginServiceProviderInterface
{
    public function boot(PluginBootContext $context): void
    {
        $pdo = $context->pdo();
        $auth = $context->auth();
        $env = $context->twig()->getEnvironment();

        $env->addExtension(new ContentEntriesTwigExtension(
            new ContentTypeRepository($pdo),
            new ContentEntryRepository($pdo),
            new ContentFieldRepository($pdo),
            new ContentEntryValueRepository($pdo),
            new MediaUrlHelper($pdo),
        ));

        // Cache the result for the current request so each call after the first
        // is a no-op — the topbar template alone calls it multiple times.
        $isAdminCache = null;
        $env->addFunction(new TwigFunction('is_cms_admin', static function () use ($pdo, $auth, &$isAdminCache): bool {
            if ($isAdminCache !== null) {
                return $isAdminCache;
            }
            try {
                if (!$auth->isLogged()) {
                    return $isAdminCache = false;
                }
                if (!CmsUserRepository::tableExists($pdo)) {
                    return $isAdminCache = false;
                }
                $uid = (int) $auth->getCurrentUID();
                if ($uid === 0) {
                    return $isAdminCache = false;
                }
                $cmsUser = CmsUserRepository::findByPhpAuthId($pdo, $uid);
                if ($cmsUser === null || (int) ($cmsUser['is_active'] ?? 1) !== 1) {
                    return $isAdminCache = false;
                }

                return $isAdminCache = (new PermissionService())->canAccessAdmin($pdo, (int) $cmsUser['id']);
            } catch (\Throwable) {
                // Never let a DB hiccup explode a public page render.
                return $isAdminCache = false;
            }
        }));

        /*
         * Airport lookup. Loads the JSON catalogue once per request (lazily on
         * first call) and memoises it. The catalogue lives in the avios theme
         * so it doesn't have to be shipped through Composer/PSR-4.
         *
         * Returns an array: { iata, city, country, flag, lat, lng, name } —
         * or null when the code is unknown. Always normalises the IATA to
         * upper-case so callers can pass user-entered values safely.
         */
        $airportsCache = null;
        $loadAirports = static function () use (&$airportsCache): array {
            if ($airportsCache !== null) {
                return $airportsCache;
            }
            $path = dirname(__DIR__, 3) . '/themes/avios/assets/data/airports.json';
            if (!is_file($path)) {
                return $airportsCache = [];
            }
            $raw = @file_get_contents($path);
            if ($raw === false) {
                return $airportsCache = [];
            }
            try {
                $decoded = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return $airportsCache = [];
            }
            return $airportsCache = is_array($decoded) ? $decoded : [];
        };
        $env->addFunction(new TwigFunction('airport', static function (string $iata) use ($loadAirports): ?array {
            $key = strtoupper(trim($iata));
            if ($key === '') {
                return null;
            }
            $data = $loadAirports();
            $row = $data[$key] ?? null;
            if (!is_array($row)) {
                return null;
            }
            $row['iata'] = $key;
            return $row;
        }));

        /*
         * Great-circle distance in kilometres (haversine). Exposed to Twig
         * so the destination detail page can show "X km from LHR" without
         * any JS. Returns an int (rounded).
         */
        $env->addFunction(new TwigFunction('haversine_km', static function (float $lat1, float $lng1, float $lat2, float $lng2): int {
            $r = 6371.0;
            $toRad = static fn (float $d): float => $d * M_PI / 180.0;
            $dLat = $toRad($lat2 - $lat1);
            $dLng = $toRad($lng2 - $lng1);
            $a = sin($dLat / 2) ** 2
                + cos($toRad($lat1)) * cos($toRad($lat2)) * sin($dLng / 2) ** 2;
            $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
            return (int) round($r * $c);
        }));

        $offPeakPicks = new OffPeakDealPicks($pdo);
        $env->addFunction(new TwigFunction('avios_off_peak_deals', static function (int $limit = 3, int $windowDays = 14) use ($offPeakPicks): array {
            return $offPeakPicks->picks($limit, $windowDays);
        }));
        $env->addFunction(new TwigFunction('avios_off_peak_days_ahead', static function (int $windowDays = 14) use ($offPeakPicks): int {
            return $offPeakPicks->offPeakDaysAhead($windowDays);
        }));
        $env->addFunction(new TwigFunction('avios_off_peak_long_haul', static function (int $windowDays = 14) use ($offPeakPicks): ?array {
            return $offPeakPicks->longHaulPick($windowDays);
        }));
    }
}
