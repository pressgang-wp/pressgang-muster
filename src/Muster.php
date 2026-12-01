<?php

namespace PressGang\Muster;

use BadMethodCallException;
use DateTimeImmutable;
use DateTimeInterface;
use LogicException;
use PressGang\Muster\Clock\FixtureClock;
use PressGang\Muster\Acf\AcfValueGenerator;
use PressGang\Muster\Acf\ContextProviders;
use PressGang\Muster\Acf\ThemeAcf;
use PressGang\Muster\Builders\AcfOptionsBuilder;
use PressGang\Muster\Builders\AttachmentBuilder;
use PressGang\Muster\Builders\CommentBuilder;
use PressGang\Muster\Builders\MenuBuilder;
use PressGang\Muster\Builders\OptionBuilder;
use PressGang\Muster\Builders\PostBuilder;
use PressGang\Muster\Builders\TermBuilder;
use PressGang\Muster\Builders\TruncateBuilder;
use PressGang\Muster\Builders\UserBuilder;
use PressGang\Muster\Patterns\Pattern;
use PressGang\Muster\Patterns\Recipe;
use PressGang\Muster\Patterns\Sequence;
use PressGang\Muster\Refs\PostRef;
use PressGang\Muster\Refs\LazyRef;
use PressGang\Muster\Victuals\Victuals;

/**
 * Base orchestration class for deterministic WordPress content provisioning.
 *
 * Subclasses implement `run()` and compose builders, patterns, and Victuals calls.
 */
abstract class Muster
{
    private ?Victuals $patternVictuals = null;

    public function __construct(protected MusterContext $context)
    {
        $epoch = static::defaultEpoch();
        if ($epoch !== null && !$this->context->hasConfiguredClock()) {
            $this->context->useDefaultClock(new FixtureClock($epoch));
        }
    }

    /**
     * Name the ownership scenario this Muster's seed belongs to.
     *
     * Every resource a run declares is owned by its scenario, under its logical
     * key: Musters reached through `call()` share the root's scenario, so a seed
     * can be split across classes, reorganised or renamed without orphaning what
     * it owns, `ref()` needs no class, and `resetOwned()` / `--fresh` cover the
     * whole seed. Only the root Muster's scenario applies. Override it with a
     * stable name (`'site'`, a theme slug) to decouple ownership from class
     * names; the default keeps a standalone Muster, such as a test scenario,
     * isolated under its own class name.
     *
     * @return string
     */
    public static function scenario(): string
    {
        return static::class;
    }

    /**
     * The ownership scope for every declaration in this run: the root Muster's scenario.
     *
     * @return string
     */
    protected function ownershipScope(): string
    {
        /** @var class-string<Muster> $root */
        $root = $this->context->callGraph()->rootOr(static::class);

        return $root::scenario();
    }

    /**
     * Define the scenario's default fixture epoch.
     *
     * Override this for repeatable date generation without a CLI flag. An
     * explicit context clock or `--epoch` takes precedence over this value.
     * Returning null captures the system clock once for the run.
     *
     * @return string|DateTimeInterface|null
     */
    public static function defaultEpoch(): string|DateTimeInterface|null
    {
        return null;
    }

    /**
     * Declare this scenario's fixtures by composing builders and patterns.
     *
     * "Seed" here means the provisioning run itself — distinct from the RNG
     * seed controlling Victuals and from the `wp capstan seed` CLI command
     * that invokes it. The same declarations run twice per reconciliation:
     * once planning (dry run), once applying.
     *
     * @return void
     */
    abstract public function run(): void;

    /**
     * Declare a named, independently selectable section of a Muster scenario.
     *
     * `--only=<name>` invokes callbacks for matching groups and does not invoke
     * skipped callbacks at all, so skipped declarations perform no WordPress
     * reads, writes, or fake-data generation. Groups cannot be nested or repeated.
     *
     * @param string $name Stable group name exposed to the CLI.
     * @param callable(): void $declarations Declarations to evaluate when selected.
     * @return void
     */
    public function group(string $name, callable $declarations): void
    {
        if (!$this->context->scope()->enterGroup($name)) {
            return;
        }

        try {
            $declarations();
        } finally {
            $this->context->scope()->leaveGroup();
        }
    }

    /**
     * Run dependent Muster classes in the declared order using this context.
     *
     * Chained Musters share the clock, random source, ownership registry,
     * declaration groups, and reconciliation report. Recursive graphs and
     * duplicate dependency execution fail loudly. Call dependencies at the
     * orchestration level rather than from inside a named group.
     *
     * @param class-string<Muster> ...$musters
     * @return void
     */
    public function call(string ...$musters): void
    {
        if ($musters === []) {
            throw new LogicException('Muster::call() requires at least one Muster class.');
        }
        if ($this->context->scope()->activeGroup() !== null) {
            throw new LogicException('Muster::call() cannot run inside a named declaration group.');
        }

        // Lock the root scenario's clock before constructing dependencies so a
        // dependency default epoch cannot silently replace the shared timeline.
        $this->context->useDefaultClock($this->context->clock());

        foreach ($musters as $musterClass) {
            $reflection = $this->assertCallableMuster($musterClass);

            /** @var class-string<Muster> $musterClass */
            $this->context->callGraph()->enter(static::class, $musterClass);
            $completed = false;

            try {
                /** @var Muster $muster */
                $muster = $reflection->newInstance($this->context);
                $muster->run();
                $completed = true;
            } finally {
                $this->context->callGraph()->leave($musterClass, $completed);
            }
        }
    }

    /**
     * Assert a `call()` target is a concrete, instantiable Muster subclass.
     *
     * @param string $musterClass
     * @return \ReflectionClass<object>
     * @throws LogicException If the class is not a Muster or is abstract.
     */
    private function assertCallableMuster(string $musterClass): \ReflectionClass
    {
        if (!is_subclass_of($musterClass, self::class)) {
            throw new LogicException(sprintf('Muster::call() target [%s] must extend %s.', $musterClass, self::class));
        }

        $reflection = new \ReflectionClass($musterClass);
        if (!$reflection->isInstantiable()) {
            throw new LogicException(sprintf('Muster::call() target [%s] must be instantiable.', $musterClass));
        }

        return $reflection;
    }

    /**
     * Create a save-time reference to a stable logical resource key.
     *
     * Keys resolve within this run's scenario (see {@see scenario()}), so any
     * Muster reached through `call()` can reference another's resources by key
     * alone. Pass another scenario's name, or its root Muster class, for an
     * explicit cross-scenario relationship. Constructing the ref performs no
     * WordPress reads or writes.
     *
     * @param string $key
     * @param string|class-string<Muster>|null $scope
     * @return LazyRef
     */
    public function ref(string $key, ?string $scope = null): LazyRef
    {
        $key = trim($key);
        if ($key === '') {
            throw new LogicException('Muster reference key must not be empty.');
        }
        if ($scope !== null && trim($scope) === '') {
            throw new LogicException('Muster reference scope must not be empty.');
        }
        if ($scope !== null && is_subclass_of($scope, self::class)) {
            $scope = $scope::scenario();
        }

        return new LazyRef($this->context, $scope ?? $this->ownershipScope(), $key);
    }

    /**
     * Start a post builder for a given post type.
     *
     * The builder must receive `key()` before `save()`.
     *
     * @param string $postType
     * @return PostBuilder
     */
    public function post(string $postType = 'post'): PostBuilder
    {
        $this->context->scope()->assertDeclarationAllowed('Post builder');

        return new PostBuilder($this->context, $postType, ownershipScope: $this->ownershipScope());
    }

    /**
     * Start a page post builder, which requires `key()` before `save()`.
     *
     * @return PostBuilder
     */
    public function page(): PostBuilder
    {
        return $this->post('page');
    }

    /**
     * Seed a declarative manifest — a plain array describing the common
     * whole-surface case ("N terms per taxonomy, N of each post type, a page
     * per template, a menu per location"). The terse default; a hand-written
     * `run()` remains the escape hatch for anything the array cannot express.
     *
     * Call it at the orchestration level (like {@see call()}), not inside a
     * named group — each manifest section opens its own group. See {@see Manifest}.
     *
     * @param array<string, mixed> $manifest
     * @return void
     */
    public function assemble(array $manifest): void
    {
        (new Manifest($this))->assemble($manifest);
    }

    /**
     * A post builder for $postType pre-filled with generated defaults: a
     * headline title, paragraph content, and the ACF values `acfFor()` derives
     * for the type. It is the "populated content" shape in one place, so a
     * seeder declares the differences (slug, terms, thumbnail) rather than the
     * whole post.
     *
     * Every default is a plain builder call — override any of them afterwards
     * exactly as on a bare {@see post()}. Generated values draw from the active
     * (pattern-scoped, when inside a Pattern) Victuals stream, so output stays
     * deterministic. This is opt-in: bare `post()` still writes only what you
     * declare, which is what the sparse "minimal" fixtures rely on.
     *
     * @param string $postType
     * @return PostBuilder
     */
    public function content(string $postType = 'post'): PostBuilder
    {
        $builder = $this->post($postType)
            ->title($this->victuals()->headline())
            ->content($this->victuals()->paragraphs(2));

        $acf = $this->acfFor($postType);
        if ($acf !== []) {
            $builder->acf($acf);
        }

        return $builder;
    }

    /**
     * Start a taxonomy term builder, which requires `key()` before `save()`.
     *
     * @param string $taxonomy
     * @param string|null $name
     * @return TermBuilder
     */
    public function term(string $taxonomy, ?string $name = null): TermBuilder
    {
        $this->context->scope()->assertDeclarationAllowed('Term builder');

        return new TermBuilder($this->context, $taxonomy, $name, $this->ownershipScope());
    }

    /**
     * Start a user builder, which requires `key()` before `save()`.
     *
     * @param string|null $login
     * @return UserBuilder
     */
    public function user(?string $login = null): UserBuilder
    {
        $this->context->scope()->assertDeclarationAllowed('User builder');

        return new UserBuilder($this->context, $login, $this->ownershipScope());
    }

    /**
     * Start an option builder, which requires `key()` before `save()`.
     *
     * @param string $key
     * @return OptionBuilder
     */
    public function option(string $key): OptionBuilder
    {
        $this->context->scope()->assertDeclarationAllowed('Option builder');

        return new OptionBuilder($this->context, $key, $this->ownershipScope());
    }

    /**
     * Start a builder for an ACF options page's field values, which requires
     * `key()` before `save()`.
     *
     * @param string $page The options page slug (`menu_slug`).
     * @return AcfOptionsBuilder
     */
    public function acfOptions(string $page): AcfOptionsBuilder
    {
        $this->context->scope()->assertDeclarationAllowed('ACF options builder');

        return new AcfOptionsBuilder($this->context, $page, $this->ownershipScope());
    }

    /**
     * Start a nav-menu builder, which requires `key()` before `save()`.
     *
     * @param string $name
     * @return MenuBuilder
     */
    public function menu(string $name): MenuBuilder
    {
        $this->context->scope()->assertDeclarationAllowed('Menu builder');

        return new MenuBuilder($this->context, $name, $this->ownershipScope());
    }

    /**
     * Start an attachment builder, which requires `key()` before `save()`.
     *
     * @param string $slug
     * @return AttachmentBuilder
     */
    public function attachment(string $slug): AttachmentBuilder
    {
        $this->context->scope()->assertDeclarationAllowed('Attachment builder');

        return new AttachmentBuilder($this->context, $slug, $this->ownershipScope());
    }

    /**
     * Start a comment or threaded-reply builder for a saved post.
     *
     * @param int|PostRef|LazyRef $post
     * @return CommentBuilder
     */
    public function comment(int|PostRef|LazyRef $post): CommentBuilder
    {
        $this->context->scope()->assertDeclarationAllowed('Comment builder');

        return new CommentBuilder($this->context, $post, $this->ownershipScope());
    }

    /**
     * Start a truncate (clean-slate reset) builder.
     *
     * @return TruncateBuilder
     */
    public function truncate(): TruncateBuilder
    {
        $this->context->scope()->assertDeclarationAllowed('Truncate builder');

        return new TruncateBuilder($this->context);
    }

    /**
     * Permanently delete every resource owned by this run's scenario.
     *
     * Unlike `truncate()`, this never selects resources merely because they
     * share a post type or taxonomy. As a declaration, it is rejected during
     * partial `--only` runs; CLI `--fresh --only` is a separate lifecycle reset.
     *
     * @return int Number of owned resources selected for deletion.
     */
    public function resetOwned(): int
    {
        $this->context->scope()->assertCompleteRun('resetOwned()');

        return $this->context->ownership()->reset($this->ownershipScope());
    }

    /**
     * Delete owned resources not touched by the current successful run.
     *
     * Explicit keep keys may preserve conditional resources not declared in
     * this run. The operation participates in plan/apply and is rejected during
     * a partial `--only` run, where skipped keys cannot be classified as stale.
     *
     * @param array<int, string> $keepKeys Additional logical keys to retain.
     * @return int Number of stale resources selected for deletion.
     */
    public function pruneOwned(array $keepKeys = []): int
    {
        $this->context->scope()->assertCompleteRun('pruneOwned()');

        return $this->context->ownership()->prune($this->ownershipScope(), $keepKeys);
    }

    /**
     * Generated ACF values for every field group targeting $target, derived
     * from the active theme's acf-json — media and relational fields are
     * backed by real fixture objects (placeholder attachments, stub posts
     * and terms) created through this Muster's context.
     *
     * Feed the result straight to a builder:
     *
     *     $this->post('event')->key('event:example')->title(…)->acf($this->acfFor('event'))->save();
     *
     * Values draw from the seeded Victuals stream, so successive calls vary
     * naturally while the run as a whole stays deterministic.
     *
     * @param string $target A post type slug or page template path.
     * @param string $variant `populated` (every field) or `minimal` (required only).
     * @return array<string, mixed>
     */
    public function acfFor(string $target, string $variant = 'populated'): array
    {
        $this->context->scope()->assertDeclarationAllowed('ACF fixture generation');

        // ACF support resources (placeholder attachments, stub posts/terms) are
        // owned by the run's scenario like everything else, so several chained
        // Musters reuse one placeholder rather than each creating their own.
        $generator = new AcfValueGenerator(
            $this->victuals(),
            ContextProviders::wire($this->context, $this->ownershipScope())
        );

        return ThemeAcf::valuesFor($target, $generator, $variant);
    }

    /**
     * Access the Victuals helper for deterministic generated values.
     *
     * During a pattern run this returns the per-pattern scoped instance.
     * Outside a pattern run, it returns the context-level seeded instance.
     *
     * @return Victuals
     */
    public function victuals(): Victuals
    {
        $this->context->scope()->assertDeclarationAllowed('Victuals generation');

        if ($this->patternVictuals !== null) {
            return $this->patternVictuals;
        }

        return $this->context->victuals();
    }

    /**
     * Return the reference instant for deterministic fixture dates.
     *
     * @return DateTimeImmutable
     */
    public function epoch(): DateTimeImmutable
    {
        return $this->context->clock()->epoch();
    }

    /**
     * Resolve a date boundary against the fixture epoch.
     *
     * @param string|DateTimeInterface $boundary
     * @return DateTimeImmutable
     */
    public function at(string|DateTimeInterface $boundary): DateTimeImmutable
    {
        return $this->context->clock()->resolve($boundary);
    }

    /**
     * Define a repeatable specification for generating multiple similar items.
     *
     * Patterns are the factory analogue in Muster. They control repetition,
     * seeding, and execution order, but do not persist data themselves — the
     * declaration returned by each iteration remains the persistence boundary.
     *
     * @param string $name Human-readable pattern identifier (for debugging/logging).
     * @return Pattern
     */
    public function pattern(string $name): Pattern
    {
        $this->context->scope()->assertDeclarationAllowed('Pattern');

        return new Pattern($name, $this->context, $this);
    }

    /**
     * Instantiate a reusable Recipe class for this seeding context.
     *
     * A Recipe (a `PressGang\Muster\Patterns\Recipe` subclass, by convention in
     * the theme's `muster/Recipes/`) uses Victuals to produce a resource
     * declaration — not a Model. It writes nothing until `create()` is called or
     * a Pattern consumes it. Reusable across a seed and a test.
     *
     * @param class-string<Recipe> $recipe
     * @return Recipe
     * @throws LogicException If $recipe is not a Recipe subclass.
     */
    public function recipe(string $recipe): Recipe
    {
        $this->context->scope()->assertDeclarationAllowed('Recipe');

        if (!is_subclass_of($recipe, Recipe::class)) {
            throw new LogicException(sprintf('Muster::recipe() expects a %s subclass; received [%s].', Recipe::class, $recipe));
        }

        return new $recipe($this);
    }

    /**
     * Create an immutable cycling value sequence for Pattern iterations.
     *
     * Each value is derived from the one-based iteration index; the sequence
     * holds no cursor, so the same iteration always receives the same value
     * regardless of evaluation order.
     *
     * @param mixed ...$values
     * @return Sequence
     */
    public function sequence(mixed ...$values): Sequence
    {
        $this->context->scope()->assertDeclarationAllowed('Sequence');

        return new Sequence(...$values);
    }

    /**
     * Scope Victuals for a single pattern execution.
     *
     * Internal lifecycle hook used by `PatternRunner` to ensure all Victuals calls in one
     * pattern run share the same seeded generator instance.
     *
     * @param Victuals $victuals
     * @return void
     */
    public function beginPatternVictualsScope(Victuals $victuals): void
    {
        $this->patternVictuals = $victuals;
    }

    /**
     * End the active pattern Victuals scope.
     *
     * Internal lifecycle hook paired with `beginPatternVictualsScope()`.
     *
     * @return void
     */
    public function endPatternVictualsScope(): void
    {
        $this->patternVictuals = null;
    }

    /**
     * Resolve post-type shorthand calls to `post($postType)`.
     *
     * Method resolution is guarded by `post_type_exists()`.
     * If the first argument is provided, it is applied as the builder title.
     *
     * See: https://developer.wordpress.org/reference/functions/post_type_exists/
     *
     * @param string $method
     * @param array<int, mixed> $args
     * @return mixed
     */
    public function __call(string $method, array $args): mixed
    {
        if (function_exists('post_type_exists') && post_type_exists($method)) {
            /** @var string|null $title */
            $title = $args[0] ?? null;

            $builder = $this->post($method);

            if ($title !== null) {
                $builder->title($title);
            }

            return $builder;
        }

        throw new BadMethodCallException(
            sprintf('%s method [%s] does not exist.', static::class, $method)
        );
    }
}
