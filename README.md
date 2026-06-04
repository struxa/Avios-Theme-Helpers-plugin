# Avios Theme Helpers

Twig helpers for the [Avios / airline theme](https://github.com/struxa/airline-theme) on [Struxa CMS](https://github.com/struxa/struxa). Keeps theme-specific logic in a plugin so Struxa core self-updates do not overwrite custom bootstrap code.

**Requirements:** Struxa CMS 1.1.0+, PHP 8.1+.

**Companion plugins (optional but used on the FL350 home page):**

- [airline-theme](https://github.com/struxa/airline-theme) — `themes/avios` (provides `assets/data/airports.json` for `airport()`)
- **British Airways off-peak** — powers `avios_off_peak_*` Twig functions when installed

---

## Install

From your Struxa site root:

```bash
git clone https://github.com/struxa/Avios-Theme-Helpers-plugin.git plugins/avios-theme-helpers-plugin
```

Activate **Avios Theme Helpers** under **Admin → Extensions → Plugins**.

## Update

```bash
cd plugins/avios-theme-helpers-plugin
git pull
```

---

## Twig functions

| Function | Description |
|----------|-------------|
| `content_entries(type_slug, limit)` | Published entries for a content type with field values keyed by `field_key`. |
| `is_cms_admin()` | Whether the current viewer can access the CMS admin. |
| `airport(iata)` | Airport record from `themes/avios/assets/data/airports.json` (`city`, `country`, `lat`, `lng`, …) or `null`. |
| `haversine_km(lat1, lng1, lat2, lng2)` | Great-circle distance in km (integer). |
| `avios_off_peak_deals(limit, windowDays)` | Off-peak deal picks for the home ticker (needs off-peak plugin + data). |
| `avios_off_peak_days_ahead(windowDays)` | Count of off-peak days in the window. |
| `avios_off_peak_long_haul(windowDays)` | Single long-haul off-peak highlight or `null`. |

---

## License

MIT — see `plugin.json`.
