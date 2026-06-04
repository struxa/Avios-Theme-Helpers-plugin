<?php

declare(strict_types=1);

namespace AviosThemeHelpersPlugin;

use App\Content\ContentEntryRepository;
use App\Content\ContentEntryValueRepository;
use App\Content\ContentFieldRepository;
use App\Content\ContentTypeRepository;
use App\Media\MediaUrlHelper;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Exposes published content-type entries to themes with ALL custom field values
 * keyed by their field_key (unlike core's ContentTypeCardsTwigExtension which
 * only surfaces a fixed card-style subset).
 *
 * Originally lived at src/Twig/ContentEntriesTwigExtension.php; moved into this
 * plugin so Struxa CMS self-updates can't clobber it.
 *
 * Usage in Twig:
 *   {% set hero = content_entries('homepage_hero', 1) %}
 *   {% if hero.entries|length %}
 *     {% set h = hero.entries[0] %}
 *     <h2>{{ h.fields.heading_line_1 }} <span>{{ h.fields.heading_line_2 }}</span></h2>
 *     <p>{{ h.fields.subtitle }}</p>
 *     {% if h.featured_url %}<img src="{{ h.featured_url }}" alt="">{% endif %}
 *   {% endif %}
 *
 * Returns:
 *   { type: ContentType|null, entries: [ { row: <db row>, fields: <field_key=>string>, featured_url: string } ] }
 */
final class ContentEntriesTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly ContentTypeRepository $types,
        private readonly ContentEntryRepository $entries,
        private readonly ContentFieldRepository $fields,
        private readonly ContentEntryValueRepository $values,
        private readonly MediaUrlHelper $mediaUrls,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('content_entries', $this->contentEntries(...)),
        ];
    }

    /**
     * @return array{type: ?\App\Content\ContentType, entries: list<array{row: array<string, mixed>, fields: array<string, string>, featured_url: string}>}
     */
    public function contentEntries(string $typeSlug, string|int $limit = 12): array
    {
        $typeSlug = trim($typeSlug);
        if ($typeSlug === '') {
            return ['type' => null, 'entries' => []];
        }

        $type = $this->types->findBySlug($typeSlug) ?? $this->types->findBySlugCaseInsensitive($typeSlug);
        if ($type === null) {
            return ['type' => null, 'entries' => []];
        }

        $n = is_int($limit) ? $limit : (int) preg_replace('/\D+/', '', (string) $limit);
        if ($n < 1) {
            $n = 1;
        }
        $n = max(1, min(50, $n));

        $rows = $this->entries->publishedForContentTypePaged($type->id, 1, $n);
        if ($rows === []) {
            return ['type' => $type, 'entries' => []];
        }

        $fieldDefs = $this->fields->forTypeOrdered($type->id);
        /** @var array<int, string> $fieldKeyById */
        $fieldKeyById = [];
        foreach ($fieldDefs as $f) {
            $fieldKeyById[$f->id] = $f->fieldKey;
        }

        $out = [];
        foreach ($rows as $row) {
            $entryId = (int) $row['id'];
            $valuesById = $this->values->valuesByFieldIdForEntry($entryId);

            $fields = [];
            foreach ($fieldKeyById as $fid => $key) {
                $fields[$key] = (string) ($valuesById[$fid] ?? '');
            }

            $featuredUrl = '';
            $fid = $row['featured_image_id'] ?? null;
            if ($fid !== null && $fid !== '' && (int) $fid > 0) {
                $featuredUrl = $this->mediaUrls->pathForId((int) $fid);
            }

            $out[] = [
                'row' => $row,
                'fields' => $fields,
                'featured_url' => $featuredUrl,
            ];
        }

        return ['type' => $type, 'entries' => $out];
    }
}
