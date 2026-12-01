<?php

namespace PressGang\Muster\Tests;

use LogicException;
use PHPUnit\Framework\TestCase;
use PressGang\Muster\Acf\AcfRefs;
use PressGang\Muster\Adapters\AcfAdapterInterface;
use PressGang\Muster\Muster;
use PressGang\Muster\MusterContext;
use PressGang\Muster\Refs\PostRef;
use PressGang\Muster\Refs\TermRef;
use PressGang\Muster\Refs\UserRef;
use PressGang\Muster\Victuals\VictualsFactory;

final class AcfRefsMuster extends Muster
{
    public function run(): void
    {
    }
}

final class RecordingAcfAdapter implements AcfAdapterInterface
{
    /**
     * @var array<int, array{fields: array<string, mixed>, objectType: string, objectId: int}>
     */
    public array $writes = [];

    /**
     * @param array<string, mixed> $fields
     * @param string $objectType
     * @param int $objectId
     * @return void
     */
    public function updateFields(array $fields, string $objectType, int $objectId): void
    {
        $this->writes[] = ['fields' => $fields, 'objectType' => $objectType, 'objectId' => $objectId];
    }
}

final class AcfRefsTest extends TestCase
{
    protected function setUp(): void
    {
        reset_wordpress_stub_state();
    }

    public function testRefsAreReplacedWithIdsAtAnyDepth(): void
    {
        $value = [
            'hero_image' => new PostRef(12, 'attachment', 'hero'),
            'topic' => new TermRef(4, 'topic', 'news'),
            'author' => new UserRef(3, 'editor'),
            'panels' => [['image' => new PostRef(13, 'attachment', 'panel'), 'heading' => 'Kept']],
        ];

        self::assertSame(
            ['hero_image' => 12, 'topic' => 4, 'author' => 3, 'panels' => [['image' => 13, 'heading' => 'Kept']]],
            AcfRefs::resolve($value)
        );
    }

    public function testSavedAndLazyRefsReachTheAdapterAsIds(): void
    {
        $adapter = new RecordingAcfAdapter();
        $muster = new AcfRefsMuster(new MusterContext(new VictualsFactory(), acf: $adapter));

        $lazy = $muster->ref('page:related');
        $related = $muster->page()->key('page:related')->title('Related')->slug('related')->save();

        $muster->page()
            ->key('page:home')
            ->title('Home')
            ->slug('home')
            ->acf(['related' => $lazy, 'rows' => [['page' => $related]]])
            ->save();

        self::assertSame(
            ['related' => $related->id(), 'rows' => [['page' => $related->id()]]],
            end($adapter->writes)['fields']
        );
    }

    public function testAnUnresolvedLazyRefFailsLoudly(): void
    {
        $muster = new AcfRefsMuster(new MusterContext(new VictualsFactory(), acf: new RecordingAcfAdapter()));

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('is unresolved');

        $muster->page()
            ->key('page:home')
            ->title('Home')
            ->slug('home')
            ->acf(['related' => $muster->ref('page:missing')])
            ->save();
    }
}
