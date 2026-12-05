<?php

declare(strict_types=1);

namespace RoundlyConsulting\Tickets\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\App;
use RoundlyConsulting\Sluggable\SlugManager;
use RoundlyConsulting\Sluggable\Support\Slugger;
use RoundlyConsulting\Tickets\Exceptions\InvalidTagException;
use RoundlyConsulting\Tickets\Models\Ticket;
use RoundlyConsulting\Tickets\Models\TicketTag;

/**
 * Validation and lookup of tags, shared by the tag actions.
 *
 * @internal
 */
final class TagInput
{
    public static function name(string $name): string
    {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 64 || self::slug($name) === '') {
            throw InvalidTagException::invalidName();
        }

        return $name;
    }

    public static function color(?string $color): ?string
    {
        if ($color === null) {
            return null;
        }

        if (preg_match('/^#[0-9a-f]{6}$/i', $color) !== 1) {
            throw InvalidTagException::invalidColor($color);
        }

        return strtolower($color);
    }

    /**
     * The slug a tag of this name has — what lookups by name compare. Built from the tag model's
     * own slug definition, so it is cut where the stored slug is cut (80 characters): a name that
     * transliterates long (64 × `щ`) would otherwise never match its tag again.
     */
    public static function slug(string $name): string
    {
        $definition = App::make(SlugManager::class)->model(TicketModels::tag())->options()->get('slug');

        return Slugger::slugify($name, $definition->format, $definition->languageFor(null));
    }

    /**
     * The tag with this name in one scope (a project, or the global tags with null) — a
     * soft-deleted one included, because its slug stays taken: a name is a tag's for good.
     *
     * Called under the `lock:tags` advisory row, and a locking read: on MySQL's REPEATABLE READ
     * a plain read would see the snapshot an earlier read of the transaction opened — before the
     * wait on the lock — and miss a tag the lock's previous holder just committed.
     */
    public static function find(string $name, ?string $projectType, int|string|null $projectId): ?TicketTag
    {
        return self::inScope(TicketModels::tag()::withTrashed(), $projectType, $projectId)
            ->where('slug', self::slug($name))
            ->lockForUpdate()
            ->first();
    }

    /**
     * Whether a tag may sit on the ticket: global, or of the ticket's own project.
     */
    public static function fits(TicketTag $tag, Ticket $ticket): bool
    {
        return $tag->project_type === null
            || ($tag->project_type === $ticket->project_type && (string) $tag->project_id === (string) $ticket->project_id);
    }

    /**
     * @template TBuilder of Builder<TicketTag>
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function inScope(Builder $query, ?string $projectType, int|string|null $projectId): Builder
    {
        return $projectType === null
            ? $query->whereNull('project_type')
            : $query->where('project_type', $projectType)->where('project_id', $projectId);
    }
}
