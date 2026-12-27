<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\DesignItem;
use App\Models\Document;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * OWN-2026-024 S0.40 — what the client portal shows of the design work (Owner decisions 2026-12-27: "Chỉ mục đã gửi" and
 * "Vẫn cho thấy").
 *
 * A client sees an item once it was sent to them. An item they sent back for changes stays visible, as being revised, until it is
 * sent again; its documents added or changed since they sent it back are hidden until then. An item never sent, and its
 * documents, are not shown at all. The caller keeps its own company and project filter; this only narrows within it.
 */
final class ClientDesignScope
{
    /** States an item only reaches after it was sent. */
    private const SENT = [
        DesignItem::STATUS_SENT_TO_CLIENT,
        DesignItem::STATUS_REVISION_REQUESTED,
        DesignItem::STATUS_APPROVED,
        DesignItem::STATUS_FINAL,
    ];

    /**
     * An item back in an internal state was sent before only if the client asked for changes: that is the only way back, and it
     * always counts a revision.
     *
     * @param Builder<DesignItem> $items
     */
    public static function apply(Builder $items): void
    {
        $items->where(static function (Builder $sent): void {
            $sent->whereIn('review_status', self::SENT)->orWhere('revision_count', '>', 0);
        });
    }

    public static function beingRevised(DesignItem $item): bool
    {
        return !in_array($item->review_status, [DesignItem::STATUS_SENT_TO_CLIENT, DesignItem::STATUS_APPROVED, DesignItem::STATUS_FINAL], true);
    }

    /** The state in the client's words; the internal steps of a revision are all "being revised". */
    public static function statusLabel(DesignItem $item): string
    {
        return match ($item->review_status) {
            DesignItem::STATUS_SENT_TO_CLIENT => 'Đã gửi khách',
            DesignItem::STATUS_APPROVED => 'Đã duyệt',
            DesignItem::STATUS_FINAL => 'Hoàn thành',
            default => 'Đang chỉnh sửa',
        };
    }

    /**
     * Leaves out of a client's documents those of design items the client may not see (yet). A later version of a document
     * belongs to the same item as the document it replaces.
     *
     * @param Collection<int, Document> $documents with linked_entity_type, linked_entity_id, parent_document_id and updated_at
     *
     * @return Collection<int, Document>
     */
    public static function documents(Collection $documents, string $tenantId): Collection
    {
        $itemIds = [];
        foreach ($documents as $document) {
            $itemIds[(string) $document->getKey()] = self::designItemId($document, $tenantId);
        }

        // created_at, not requested_at: some MariaDB settings move that column whenever the revision is updated.
        $query = DesignItem::query()->withMax('revisions as sent_back_at', 'created_at');
        self::apply($query);
        $query->where('tenant_id', $tenantId)->whereIn('id', array_filter($itemIds));
        $items = $query->get()->keyBy('id');

        return $documents->filter(static function (Document $document) use ($itemIds, $items): bool {
            $itemId = $itemIds[(string) $document->getKey()];
            if ($itemId === null) {
                return true;
            }
            $item = $items->get($itemId);
            if (!$item instanceof DesignItem) {
                return false;
            }
            if (!self::beingRevised($item)) {
                return true;
            }
            $sentBackAt = $item->getAttribute('sent_back_at');
            $changedAt = $document->getAttribute('updated_at');

            return $sentBackAt !== null && $changedAt !== null && Carbon::parse($changedAt)->lessThanOrEqualTo(Carbon::parse($sentBackAt));
        })->values();
    }

    /** The design item a document, or the document it is a later version of, belongs to. */
    private static function designItemId(Document $document, string $tenantId): ?string
    {
        $seen = [];
        $current = $document;
        while ($current instanceof Document) {
            if ($current->getAttribute('linked_entity_type') === Document::ENTITY_TYPE_DESIGN_ITEM) {
                return (string) $current->getAttribute('linked_entity_id');
            }
            $seen[] = (string) $current->getKey();
            $parentId = (string) $current->getAttribute('parent_document_id');
            $current = $parentId === '' || in_array($parentId, $seen, true)
                ? null
                : Document::query()->withoutGlobalScopes()->where('tenant_id', $tenantId)->whereKey($parentId)->first();
        }

        return null;
    }
}
