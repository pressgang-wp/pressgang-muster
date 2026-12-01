<?php

namespace PressGang\Muster\Adapters;

use LogicException;

/**
 * ACF adapter backed by the real `update_field()` API.
 *
 * Values are passed straight through, so anything `update_field()` accepts works:
 * scalars, post/term/user IDs for relational fields, arrays of row arrays for
 * repeaters, and keyed arrays for groups.
 *
 * Field-name selectors are resolved to field keys first, from the field groups
 * ACF locates on the object being written. `update_field()` given a bare name
 * looks the field up across every registered field, so a common name such as
 * `content` can resolve to a same-named sub-field of an unrelated group and store
 * the wrong field reference — for a flexible content field that breaks the editor.
 * Key selectors (`field_…`) and names no located group declares pass through.
 *
 * Invariant: when ACF is inactive this degrades to a silent no-op, matching
 * `NullAcfAdapter` semantics, so seed runs never fail on a missing plugin.
 *
 * See: https://www.advancedcustomfields.com/resources/update_field/
 * See: https://www.advancedcustomfields.com/resources/acf_get_field_groups/
 */
final class LiveAcfAdapter implements AcfAdapterInterface
{
    /**
     * Persist ACF fields for a saved WordPress object.
     *
     * Object targets are translated to ACF's post-id shape:
     * `post` => int, `term` => "term_{id}", `user` => "user_{id}", `option` => "option".
     *
     * @param array<string, mixed> $fields Values keyed by field key or top-level field name.
     * @param string $objectType
     * @param int $objectId
     * @return void
     * @throws LogicException If a field name maps to different keys in the groups located on the object.
     */
    public function updateFields(array $fields, string $objectType, int $objectId): void
    {
        if (!function_exists('update_field')) {
            return;
        }

        $target = $this->resolveTarget($objectType, $objectId);
        $keys = null;

        foreach ($fields as $selector => $value) {
            $selector = (string) $selector;

            if (!str_starts_with($selector, 'field_')) {
                $keys ??= $this->fieldKeys($objectType, $objectId);
                $selector = $this->keyFor($selector, $keys, $objectType, $objectId);
            }

            update_field($selector, $value, $target);
        }
    }

    /**
     * @param string $objectType
     * @param int $objectId
     * @return int|string
     */
    private function resolveTarget(string $objectType, int $objectId): int|string
    {
        return match ($objectType) {
            'term' => 'term_' . $objectId,
            'user' => 'user_' . $objectId,
            'option' => 'option',
            default => $objectId,
        };
    }

    /**
     * Map each top-level field name to the keys declaring it on the object.
     *
     * Read-only. Options use every group located on an options page, since ACF
     * stores all options-page values against the one `option` target.
     *
     * @param string $objectType
     * @param int $objectId
     * @return array<string, list<string>>
     */
    private function fieldKeys(string $objectType, int $objectId): array
    {
        if (!function_exists('acf_get_field_groups') || !function_exists('acf_get_fields')) {
            return [];
        }

        $keys = [];

        foreach ($this->locatedGroups($objectType, $objectId) as $group) {
            foreach ((array) acf_get_fields($group) as $field) {
                $name = (string) ($field['name'] ?? '');
                $key = (string) ($field['key'] ?? '');

                if ($name !== '' && $key !== '' && !in_array($key, $keys[$name] ?? [], true)) {
                    $keys[$name][] = $key;
                }
            }
        }

        return $keys;
    }

    /**
     * The field groups ACF locates on the object.
     *
     * See: https://www.advancedcustomfields.com/resources/acf_get_field_groups/
     *
     * @param string $objectType
     * @param int $objectId
     * @return array<int, array<string, mixed>>
     */
    private function locatedGroups(string $objectType, int $objectId): array
    {
        if ($objectType === 'option') {
            return array_values(array_filter(
                (array) acf_get_field_groups(),
                fn (array $group): bool => $this->locatedOnOptionsPage($group)
            ));
        }

        $filter = match ($objectType) {
            'post' => ['post_id' => $objectId],
            'term' => ['taxonomy' => $this->taxonomyOf($objectId)],
            'user' => ['user_id' => $objectId],
            default => null,
        };

        return $filter === null || in_array(null, $filter, true) ? [] : (array) acf_get_field_groups($filter);
    }

    /**
     * @param array<string, mixed> $group
     * @return bool
     */
    private function locatedOnOptionsPage(array $group): bool
    {
        foreach ((array) ($group['location'] ?? []) as $andGroup) {
            foreach ((array) $andGroup as $rule) {
                if (($rule['param'] ?? '') === 'options_page' && ($rule['operator'] ?? '') === '==') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param int $termId
     * @return string|null
     */
    private function taxonomyOf(int $termId): ?string
    {
        if (!function_exists('get_term')) {
            return null;
        }

        $term = get_term($termId);

        return is_object($term) && isset($term->taxonomy) ? (string) $term->taxonomy : null;
    }

    /**
     * @param string $name
     * @param array<string, list<string>> $keys
     * @param string $objectType
     * @param int $objectId
     * @return string The field key, or the name when no located group declares it.
     * @throws LogicException If the name maps to more than one key.
     */
    private function keyFor(string $name, array $keys, string $objectType, int $objectId): string
    {
        $candidates = $keys[$name] ?? [];

        if (count($candidates) > 1) {
            throw new LogicException(sprintf(
                'ACF field name [%s] is ambiguous on %s %d: it matches %s. Select the field by key instead.',
                $name,
                $objectType,
                $objectId,
                implode(', ', $candidates)
            ));
        }

        return $candidates[0] ?? $name;
    }
}
