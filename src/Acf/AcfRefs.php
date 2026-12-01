<?php

namespace PressGang\Muster\Acf;

use PressGang\Muster\Refs\LazyRef;
use PressGang\Muster\Refs\PostRef;
use PressGang\Muster\Refs\TermRef;
use PressGang\Muster\Refs\UserRef;

/**
 * Replaces Muster refs inside ACF values with the WordPress IDs ACF stores.
 *
 * Image, file, gallery, post object, relationship, taxonomy and user fields all
 * store IDs, so `acf(['hero_image' => $image])` can take the ref an attachment's
 * `save()` returned, or a `ref('attachment:hero')` captured before it exists,
 * anywhere in the value — including inside repeater, group and flexible rows.
 * Other values pass through unchanged. Resolution reads the ownership registry
 * only and never writes.
 */
final class AcfRefs
{
    /**
     * Resource types an ACF relational field can store the ID of.
     */
    private const RELATABLE = ['post', 'attachment', 'term', 'user'];

    /**
     * @param mixed $value An ACF value, or an array of them at any depth.
     * @return mixed The value with every ref replaced by its ID.
     * @throws \LogicException If a LazyRef is unresolved or names a resource ACF cannot store.
     */
    public static function resolve(mixed $value): mixed
    {
        return match (true) {
            $value instanceof PostRef => $value->id(),
            $value instanceof TermRef => $value->termId(),
            $value instanceof UserRef => $value->userId(),
            $value instanceof LazyRef => $value->resolve(self::RELATABLE)->id(),
            is_array($value) => array_map(self::resolve(...), $value),
            default => $value,
        };
    }
}
