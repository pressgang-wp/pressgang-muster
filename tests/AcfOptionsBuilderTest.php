<?php

namespace PressGang\Muster\Tests;

use LogicException;
use PHPUnit\Framework\TestCase;
use PressGang\Muster\Adapters\LiveAcfAdapter;
use PressGang\Muster\Muster;
use PressGang\Muster\MusterContext;
use PressGang\Muster\Ownership\OwnershipConflict;
use PressGang\Muster\Refs\PostRef;
use PressGang\Muster\Results\OperationAction;
use PressGang\Muster\Victuals\VictualsFactory;

final class OptionsPageMuster extends Muster
{
    public function run(): void
    {
    }
}

final class AcfOptionsBuilderTest extends TestCase
{
    protected function setUp(): void
    {
        reset_wordpress_stub_state();
        $GLOBALS['__muster_acf_options_pages'] = ['site-options' => ['menu_slug' => 'site-options', 'post_id' => 'options']];
        $GLOBALS['__muster_acf_field_groups'] = [[
            'key' => 'group_footer',
            '__located' => [['options_page' => 'site-options']],
            'location' => [[['param' => 'options_page', 'operator' => '==', 'value' => 'site-options']]],
            'fields' => [
                ['name' => 'funding_statement', 'key' => 'field_funding'],
                ['name' => 'partners', 'key' => 'field_partners'],
            ],
        ]];
    }

    public function testSaveWritesNamedFieldsByKeyWithRefsAsIds(): void
    {
        $context = $this->context();
        $muster = new OptionsPageMuster($context);

        $muster->acfOptions('site-options')
            ->key('options:site')
            ->acf([
                'funding_statement' => 'Funded by the NIHR.',
                'partners' => [['name' => 'UWE', 'logo' => new PostRef(12, 'attachment', 'uwe')]],
            ])
            ->save();

        self::assertSame(
            [
                ['selector' => 'field_funding', 'value' => 'Funded by the NIHR.', 'target' => 'option'],
                ['selector' => 'field_partners', 'value' => [['name' => 'UWE', 'logo' => 12]], 'target' => 'option'],
            ],
            $GLOBALS['__muster_acf_updates']
        );
        self::assertSame(OperationAction::Create, $this->lastAction($context));
    }

    public function testPlanningReportsWithoutWriting(): void
    {
        $context = $this->context(dryRun: true);
        $muster = new OptionsPageMuster($context);

        $muster->acfOptions('site-options')->key('options:site')->acf(['funding_statement' => 'x'])->save();

        self::assertSame([], $GLOBALS['__muster_acf_updates']);
        self::assertSame(OperationAction::Create, $this->lastAction($context));
    }

    public function testExistingUnownedValuesRequireAdopt(): void
    {
        $GLOBALS['__muster_acf_values']['option']['funding_statement'] = 'Set by an editor.';
        $muster = new OptionsPageMuster($this->context());

        $this->expectException(OwnershipConflict::class);
        $this->expectExceptionMessage('call adopt()');

        $muster->acfOptions('site-options')->key('options:site')->acf(['funding_statement' => 'x'])->save();
    }

    public function testAdoptedPageReportsUpdateAndARerunStaysOwned(): void
    {
        $GLOBALS['__muster_acf_values']['option']['funding_statement'] = 'Set by an editor.';

        $firstContext = $this->context();
        $first = new OptionsPageMuster($firstContext);
        $first->acfOptions('site-options')->key('options:site')->adopt()->acf(['funding_statement' => 'x'])->save();

        $secondContext = $this->context();
        $second = new OptionsPageMuster($secondContext);
        $second->acfOptions('site-options')->key('options:site')->acf(['funding_statement' => 'y'])->save();

        self::assertSame(OperationAction::Update, $this->lastAction($firstContext));
        self::assertSame(OperationAction::Update, $this->lastAction($secondContext));
    }

    public function testResetClearsEveryFieldLocatedOnThePage(): void
    {
        $muster = new OptionsPageMuster($this->context());
        $muster->acfOptions('site-options')->key('options:site')->acf(['funding_statement' => 'x'])->save();

        self::assertSame(1, $muster->resetOwned());
        self::assertSame(
            [['selector' => 'field_funding', 'target' => 'option'], ['selector' => 'field_partners', 'target' => 'option']],
            $GLOBALS['__muster_acf_deletes']
        );
    }

    public function testAnUnregisteredPageFailsLoudly(): void
    {
        $muster = new OptionsPageMuster($this->context());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('ACF options page [missing] is not registered.');

        $muster->acfOptions('missing')->key('options:missing')->acf(['funding_statement' => 'x'])->save();
    }

    public function testAPageWithACustomPostIdIsRejected(): void
    {
        $GLOBALS['__muster_acf_options_pages']['theme'] = ['menu_slug' => 'theme', 'post_id' => 'theme_settings'];
        $muster = new OptionsPageMuster($this->context());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('only the default option target is supported');

        $muster->acfOptions('theme')->key('options:theme')->acf(['funding_statement' => 'x'])->save();
    }

    public function testSavingWithoutFieldsFailsLoudly(): void
    {
        $muster = new OptionsPageMuster($this->context());

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('declares no fields');

        $muster->acfOptions('site-options')->key('options:site')->save();
    }

    private function context(bool $dryRun = false): MusterContext
    {
        return new MusterContext(new VictualsFactory(), acf: new LiveAcfAdapter(), dryRun: $dryRun);
    }

    private function lastAction(MusterContext $context): OperationAction
    {
        $operations = $context->report()->operations();

        return end($operations)->action();
    }
}
