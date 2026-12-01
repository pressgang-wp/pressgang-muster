<?php

namespace PressGang\Muster\Tests;

use PHPUnit\Framework\TestCase;
use PressGang\Muster\Adapters\LiveAcfAdapter;

final class LiveAcfAdapterTest extends TestCase
{
    protected function setUp(): void
    {
        reset_wordpress_stub_state();
    }

    public function testPostFieldsPassThroughWithIntTarget(): void
    {
        (new LiveAcfAdapter())->updateFields(['headline' => 'Hello', 'count' => 3], 'post', 42);

        self::assertSame(
            [
                ['selector' => 'headline', 'value' => 'Hello', 'target' => 42],
                ['selector' => 'count', 'value' => 3, 'target' => 42],
            ],
            $GLOBALS['__muster_acf_updates']
        );
    }

    public function testTermUserAndOptionTargetsAreTranslated(): void
    {
        $adapter = new LiveAcfAdapter();
        $adapter->updateFields(['colour' => 'red'], 'term', 7);
        $adapter->updateFields(['role_note' => 'x'], 'user', 9);
        $adapter->updateFields(['footer_text' => 'y'], 'option', 0);

        $targets = array_column($GLOBALS['__muster_acf_updates'], 'target');
        self::assertSame(['term_7', 'user_9', 'option'], $targets);
    }

    public function testComplexValuesPassThroughUntouched(): void
    {
        $rows = [['heading' => 'One'], ['heading' => 'Two']];
        (new LiveAcfAdapter())->updateFields(['slides' => $rows], 'post', 5);

        self::assertSame($rows, $GLOBALS['__muster_acf_updates'][0]['value']);
    }

    public function testNameSelectorsResolveToKeysOfGroupsLocatedOnThePost(): void
    {
        $GLOBALS['__muster_acf_field_groups'] = [
            $this->group('group_page', [['post_id' => 5]], [['name' => 'content', 'key' => 'field_page_content']]),
            $this->group('group_other', [['post_id' => 9]], [['name' => 'content', 'key' => 'field_other_content']]),
        ];

        (new LiveAcfAdapter())->updateFields(['content' => [['acf_fc_layout' => 'text']]], 'post', 5);

        self::assertSame('field_page_content', $GLOBALS['__muster_acf_updates'][0]['selector']);
    }

    public function testKeySelectorsAndUnlocatedNamesPassThrough(): void
    {
        $GLOBALS['__muster_acf_field_groups'] = [
            $this->group('group_page', [['post_id' => 5]], [['name' => 'headline', 'key' => 'field_headline']]),
        ];

        (new LiveAcfAdapter())->updateFields(['field_explicit' => 1, 'code_registered' => 2], 'post', 5);

        self::assertSame(
            ['field_explicit', 'code_registered'],
            array_column($GLOBALS['__muster_acf_updates'], 'selector')
        );
    }

    public function testANameDeclaredWithTwoKeysOnTheObjectFailsLoudly(): void
    {
        $GLOBALS['__muster_acf_field_groups'] = [
            $this->group('group_a', [['post_id' => 5]], [['name' => 'intro', 'key' => 'field_a_intro']]),
            $this->group('group_b', [['post_id' => 5]], [['name' => 'intro', 'key' => 'field_b_intro']]),
        ];

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('ACF field name [intro] is ambiguous on post 5');

        (new LiveAcfAdapter())->updateFields(['intro' => 'x'], 'post', 5);
    }

    public function testOptionNamesResolveAcrossOptionsPageGroups(): void
    {
        $GLOBALS['__muster_acf_field_groups'] = [
            $this->group('group_footer', [], [['name' => 'partners', 'key' => 'field_partners']], 'options_page', 'site-options'),
            $this->group('group_event', [], [['name' => 'partners', 'key' => 'field_event_partners']], 'post_type', 'event'),
        ];

        (new LiveAcfAdapter())->updateFields(['partners' => []], 'option', 0);

        self::assertSame(
            ['selector' => 'field_partners', 'value' => [], 'target' => 'option'],
            $GLOBALS['__muster_acf_updates'][0]
        );
    }

    public function testTermNamesResolveThroughTheTermsTaxonomy(): void
    {
        $GLOBALS['__muster_wp_terms'] = [['term_id' => 7, 'taxonomy' => 'topic', 'slug' => 'news', 'name' => 'News']];
        $GLOBALS['__muster_acf_field_groups'] = [
            $this->group('group_topic', [['taxonomy' => 'topic']], [['name' => 'colour', 'key' => 'field_topic_colour']]),
        ];

        (new LiveAcfAdapter())->updateFields(['colour' => 'red'], 'term', 7);

        self::assertSame('field_topic_colour', $GLOBALS['__muster_acf_updates'][0]['selector']);
    }

    /**
     * @param string $key
     * @param array<int, array<string, mixed>> $located Filters acf_get_field_groups() matches this group for.
     * @param array<int, array{name: string, key: string}> $fields
     * @param string|null $param
     * @param string|null $value
     * @return array<string, mixed>
     */
    private function group(string $key, array $located, array $fields, ?string $param = null, ?string $value = null): array
    {
        return [
            'key' => $key,
            '__located' => $located,
            'location' => $param === null ? [] : [[['param' => $param, 'operator' => '==', 'value' => $value]]],
            'fields' => $fields,
        ];
    }
}
