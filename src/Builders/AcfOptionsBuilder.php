<?php

namespace PressGang\Muster\Builders;

use LogicException;
use PressGang\Muster\Acf\AcfRefs;
use PressGang\Muster\Contracts\PersistableDeclaration;
use PressGang\Muster\MusterContext;
use PressGang\Muster\Ownership\HasOwnership;
use PressGang\Muster\Ownership\OwnedResource;
use PressGang\Muster\Refs\OptionRef;
use PressGang\Muster\Results\OperationAction;
use RuntimeException;

/**
 * Fluent builder for the ACF field values of an options page.
 *
 * Use it for site-wide content an ACF options page edits — footer copy, social
 * links, partner logos — which `option()` cannot seed: ACF stores each field as
 * several options plus field-key references, written only through
 * `update_field()`. Values follow `acf()` on posts: fields selected by key or
 * by name, and refs written as IDs.
 *
 * Identity is the explicit logical key; the WordPress locator is the options
 * page slug. A Muster owns a page's values as one resource: values already on
 * the page that no Muster owns require `adopt()`, and reset or prune clears
 * every field ACF locates on the page. It does not register the options page
 * or its field groups — the theme does.
 *
 * See: https://www.advancedcustomfields.com/resources/options-page/
 */
final class AcfOptionsBuilder implements PersistableDeclaration
{
    use HasOwnership;

    public const TYPE = 'acf-options';

    /**
     * @var array<string, mixed>
     */
    private array $fields = [];

    /**
     * @param MusterContext $context
     * @param string $page The options page slug (`menu_slug`).
     * @param string|null $ownershipScope
     */
    public function __construct(
        private MusterContext $context,
        private string $page,
        ?string $ownershipScope = null,
    ) {
        if (trim($page) === '') {
            throw new LogicException('An ACF options page slug is required.');
        }

        $this->initializeOwnership($ownershipScope);
    }

    /**
     * Set the field values to write on save.
     *
     * This mutates builder state only and does not write to WordPress.
     *
     * @param array<string, mixed> $fields Values keyed by field key or top-level field name.
     * @return self
     */
    public function acf(array $fields): self
    {
        $this->fields = $fields;

        return $this;
    }

    /**
     * Persist the field values with `update_field()`.
     *
     * Reports `create` when none of the declared fields has a value yet and
     * `update` otherwise; values are not compared, so a re-run reports update.
     * Unowned existing values require `adopt()`. In planning mode this resolves
     * state and reports an operation without writing.
     *
     * See: https://www.advancedcustomfields.com/resources/update_field/
     *
     * @return OptionRef Named after the options page slug.
     * @throws LogicException If no fields are declared, the page is not registered, or the key moves page.
     * @throws RuntimeException If ACF is not active.
     */
    public function save(): OptionRef
    {
        if ($this->fields === []) {
            throw new LogicException(sprintf('ACF options page [%s] declares no fields; call acf() before save().', $this->page));
        }

        if (!function_exists('get_field') || !function_exists('update_field')) {
            throw new RuntimeException('ACF is required to seed options pages.');
        }

        $intent = $this->ownershipIntent();
        $this->context->debugDeclaration('ACF options', array_map(
            static fn (string $field): string => 'acf.' . $field,
            array_map('strval', array_keys($this->fields))
        ));

        $target = $this->target();
        $owned = $this->ownedResource($intent, $target);
        $exists = $this->hasValues($target)
            && !$this->context->ownership()->isPlannedDeleted(self::TYPE, 0, $target, $this->page);

        if ($intent !== null && $exists) {
            $this->context->ownership()->claim($intent, self::TYPE, 0, $target, $this->page);
        }

        $operation = $this->operation($exists, $intent);

        if (!$this->context->dryRun()) {
            $this->context->acf()->updateFields(AcfRefs::resolve($this->fields), 'option', 0);
            $this->context->logger()->debug(sprintf('ACF options page updated [%s].', $this->page));
        }

        $this->finalizeUpsert($this->context, $intent, $operation, self::TYPE, 0, $target, $this->page);

        return new OptionRef($this->page);
    }

    /**
     * The ACF target the page stores values against.
     *
     * Muster writes options through the `option` target, which is ACF's default;
     * a page registered with a custom `post_id` is rejected rather than written
     * to the wrong place.
     *
     * See: https://www.advancedcustomfields.com/resources/acf_add_options_page/
     *
     * @return string
     * @throws LogicException If the page is not registered or uses a custom post_id.
     */
    private function target(): string
    {
        if (!function_exists('acf_get_options_page')) {
            return 'option';
        }

        $page = acf_get_options_page($this->page);

        if (!is_array($page)) {
            throw new LogicException(sprintf('ACF options page [%s] is not registered.', $this->page));
        }

        $target = (string) ($page['post_id'] ?? 'option');

        if (!in_array($target, ['option', 'options'], true)) {
            throw new LogicException(sprintf(
                'ACF options page [%s] stores values against [%s]; only the default option target is supported.',
                $this->page,
                $target
            ));
        }

        return 'option';
    }

    /**
     * @param array{scope: string, key: string, adopt: bool}|null $intent
     * @param string $target
     * @return OwnedResource|null
     */
    private function ownedResource(?array $intent, string $target): ?OwnedResource
    {
        if ($intent === null) {
            return null;
        }

        $owned = $this->context->ownership()->resolve($intent, self::TYPE, $target);

        if ($owned !== null && $owned->locator() !== $this->page) {
            throw new LogicException(sprintf(
                'Owned ACF options [%s:%s] cannot move from page [%s] to [%s].',
                $intent['scope'],
                $intent['key'],
                $owned->locator(),
                $this->page
            ));
        }

        return $owned;
    }

    /**
     * Whether any declared field already holds a value. Read-only.
     *
     * @param string $target
     * @return bool
     */
    private function hasValues(string $target): bool
    {
        foreach (array_keys($this->fields) as $selector) {
            $value = get_field((string) $selector, $target, false);

            if ($value !== null && $value !== '' && $value !== false && $value !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param bool $exists
     * @param array{scope: string, key: string, adopt: bool}|null $intent
     * @return OperationAction
     */
    private function operation(bool $exists, ?array $intent): OperationAction
    {
        if ($exists) {
            return OperationAction::Update;
        }

        $plannedClaim = $intent !== null
            && $this->context->ownership()->isPlannedClaim($intent['scope'], $intent['key']);

        return $plannedClaim ? OperationAction::Keep : OperationAction::Create;
    }
}
