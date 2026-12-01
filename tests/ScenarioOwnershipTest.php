<?php

namespace PressGang\Muster\Tests;

use PHPUnit\Framework\TestCase;
use PressGang\Muster\Cli\SeedCommand;
use PressGang\Muster\Muster;
use PressGang\Muster\MusterContext;
use PressGang\Muster\Ownership\OwnershipRegistry;
use PressGang\Muster\Victuals\VictualsFactory;

final class ScenarioPagesMuster extends Muster
{
    public function run(): void
    {
        $this->page()->key('page:about')->title('About')->slug('about')->save();
    }
}

final class ScenarioChildPageMuster extends Muster
{
    public function run(): void
    {
        $this->page()
            ->key('page:team')
            ->title('Team')
            ->slug('team')
            ->parent($this->ref('page:about'))
            ->save();
    }
}

final class ScenarioRootMuster extends Muster
{
    public function run(): void
    {
        $GLOBALS['__muster_seed_calls'][] = 'run';
        $this->call(ScenarioPagesMuster::class, ScenarioChildPageMuster::class);
    }
}

final class NamedScenarioRootMuster extends Muster
{
    public static function scenario(): string
    {
        return 'site';
    }

    public function run(): void
    {
        $this->call(ScenarioPagesMuster::class);
    }
}

final class ResettingScenarioRootMuster extends Muster
{
    public function run(): void
    {
        $this->call(ScenarioPagesMuster::class);
        $GLOBALS['__muster_reset_count'] = $this->resetOwned();
    }
}

final class ScenarioOwnershipTest extends TestCase
{
    protected function setUp(): void
    {
        reset_wordpress_stub_state();
        $GLOBALS['__muster_seed_calls'] = [];
    }

    public function testCalledMustersOwnTheirResourcesUnderTheRootsScenario(): void
    {
        (new ScenarioRootMuster($this->context()))->run();

        self::assertSame(
            [ScenarioRootMuster::class => ['page:about', 'page:team']],
            $this->ownedKeysByScope()
        );
    }

    public function testRefsResolveAcrossCalledMustersByKeyAlone(): void
    {
        (new ScenarioRootMuster($this->context()))->run();

        $about = get_posts(['name' => 'about', 'post_type' => 'page', 'fields' => 'ids'])[0];
        $team = get_posts(['name' => 'team', 'post_type' => 'page', 'fields' => 'ids'])[0];

        self::assertSame($about, get_post($team)->post_parent);
    }

    public function testANamedScenarioDecouplesOwnershipFromClassNames(): void
    {
        (new NamedScenarioRootMuster($this->context()))->run();

        self::assertSame(['site' => ['page:about']], $this->ownedKeysByScope());
    }

    public function testAStandaloneMusterKeepsItsOwnScenario(): void
    {
        (new ScenarioPagesMuster($this->context()))->run();

        self::assertSame([ScenarioPagesMuster::class => ['page:about']], $this->ownedKeysByScope());
    }

    public function testRefAcceptsAScenarioNameOrItsRootMusterClass(): void
    {
        (new NamedScenarioRootMuster($this->context()))->run();

        $other = new ScenarioPagesMuster($this->context());

        self::assertSame('site', $other->ref('page:about', 'site')->scope());
        self::assertSame('site', $other->ref('page:about', NamedScenarioRootMuster::class)->scope());
    }

    public function testResetOwnedCoversResourcesDeclaredByCalledMusters(): void
    {
        (new ResettingScenarioRootMuster($this->context()))->run();

        self::assertSame(1, $GLOBALS['__muster_reset_count']);
        self::assertSame([], get_posts(['post_type' => 'page', 'fields' => 'ids']));
    }

    public function testFreshRollsBackEveryCalledMusterBeforeReseeding(): void
    {
        SeedCommand::handle([ScenarioRootMuster::class], []);

        SeedCommand::handle([ScenarioRootMuster::class], ['fresh' => true]);

        self::assertContains('  Summary: create=2 update=0 keep=0 prune=2 conflict=0', $GLOBALS['__muster_wp_cli_lines']);
        self::assertCount(2, get_posts(['post_type' => 'page', 'fields' => 'ids']));
    }

    private function context(): MusterContext
    {
        return new MusterContext(new VictualsFactory());
    }

    /**
     * @return array<string, list<string>>
     */
    private function ownedKeysByScope(): array
    {
        return array_map(
            static fn (array $records): array => array_keys($records),
            (array) get_option(OwnershipRegistry::OPTION, [])
        );
    }
}
