<?php

declare(strict_types=1);

namespace TangibleDDD\Tests\Unit\Dashboard;

use PHPUnit\Framework\TestCase;
use TangibleDDD\Tests\Fakes\Dashboard\ScriptedDatabase;
use TangibleDDD\Tests\Fakes\FakeDDDConfig;
use TangibleDDD\WordPress\Admin\Dashboard\ConsumerDefinition;
use TangibleDDD\WordPress\Admin\Dashboard\Query\TraceFragmentReader;

final class TraceFragmentReaderTest extends TestCase
{
    public function test_it_reads_one_consumer_owned_fragment_including_process_ignition(): void
    {
        $db = new ScriptedDatabase();
        $db->resultSets = [
            [[
                'command_id' => 'cmd-1', 'correlation_id' => 'corr', 'command_name' => 'Lms\\CompleteCourse',
                'status' => 'success', 'source' => 'user', 'source_id' => '4', 'causation_id' => null,
                'causation_type' => null, 'duration_ms' => '20', 'peak_memory_bytes' => '1000',
                'started_at' => '2026-07-22 10:00:00', 'ended_at' => '2026-07-22 10:00:01',
                'parameters' => '{}', 'events' => '[]', 'error' => null,
            ]],
            [[
                'event_id' => 'evt-1', 'event_type' => 'Lms\\CourseCompleted', 'status' => 'completed',
                'command_id' => 'cmd-1', 'sequence' => '1', 'attempts' => '1',
                'created_at' => '2026-07-22 10:00:01',
            ]],
            [[
                'id' => '7', 'process_class' => 'Lms\\CompletionProcess', 'status' => 'running',
                'step_name' => 'award', 'waiting_for' => null, 'ignited_by_event_id' => 'evt-1',
                'created_at' => '2026-07-22 10:00:01', 'updated_at' => '2026-07-22 10:00:01',
            ]],
            [],
            [[
                'id' => '12', 'aggregate' => 'lms.learning_journey', 'aggregate_id' => 'journey-7',
                'op' => 'updated', 'version' => '4', 'event_name' => 'course_completed',
                'event_id' => 'evt-1', 'command_id' => 'cmd-1', 'correlation_id' => 'corr',
                'occurred_at' => '2026-07-22 10:00:01',
            ]],
        ];
        $consumer = new ConsumerDefinition(
            'lms',
            'Learning',
            static fn (): FakeDDDConfig => new FakeDDDConfig(),
            false,
            '#2271b1',
        );

        $fragment = (new TraceFragmentReader($consumer, $db))->read('corr');

        self::assertSame([
            'key' => 'lms',
            'label' => 'Learning',
            'accent' => '#2271b1',
            'ghost' => false,
        ], $fragment['consumer']);
        self::assertSame('evt-1', $fragment['processes'][0]['ignited_by_event_id']);
        self::assertSame('2026-07-22 10:00:01', $fragment['commands'][0]['ended_at']);
        self::assertSame('lms.learning_journey', $fragment['touches'][0]['aggregate']);
        self::assertSame('evt-1', $fragment['touches'][0]['event_id']);
        self::assertCount(5, $db->prepared);
        self::assertStringContainsString('started_at,ended_at', $db->prepared[0]['sql']);
        self::assertStringContainsString('wp_test_long_processes', $db->prepared[2]['sql']);
        self::assertStringContainsString('wp_test_touches', $db->prepared[4]['sql']);
        self::assertSame(['corr'], $db->prepared[4]['args']);
    }

    public function test_a_workflow_comes_with_its_items_and_its_recorded_passes(): void
    {
        $db = new ScriptedDatabase();
        $db->resultSets = [
            [], [], [],
            [['id' => '7', 'behaviour_configs' => '[]'], ['id' => '8', 'behaviour_configs' => '[]']],
            [],
            [['workflow_id' => '8', 'behaviour_idx' => '0', 'phase' => '1', 'item_key' => 'a', 'status' => 'done', 'attempts' => '1']],
            [['workflow_id' => '8', 'command_id' => 'cmd-1', 'steps' => '[{"behaviour_idx":0,"phase":1,"status":"completed","items":{"a":"done"}}]']],
        ];
        $consumer = new ConsumerDefinition('lms', 'Learning', static fn (): FakeDDDConfig => new FakeDDDConfig());

        [$first, $second] = (new TraceFragmentReader($consumer, $db))->read('corr')['workflows'];

        self::assertSame([[], []], [$first['items'], $first['passes']]);
        self::assertSame('a', $second['items'][0]['item_key']);
        self::assertSame(
            [['command_id' => 'cmd-1', 'steps' => [['behaviour_idx' => 0, 'phase' => 1, 'status' => 'completed', 'items' => ['a' => 'done']]]]],
            $second['passes'],
        );
        self::assertSame([7, 8], end($db->prepared)['args']);
    }

    public function test_it_reports_and_skips_a_missing_consumer_table(): void
    {
        $db = new ScriptedDatabase();
        $db->missingTables = ['wp_test_behaviour_workflows'];
        $db->resultSets = [[], [], [], []];
        $consumer = new ConsumerDefinition(
            'lms',
            'Learning',
            static fn (): FakeDDDConfig => new FakeDDDConfig(),
        );

        $fragment = (new TraceFragmentReader($consumer, $db))->read('corr');

        self::assertSame([], $fragment['workflows']);
        self::assertSame('missing_table', $fragment['warnings'][0]['code']);
        self::assertSame('behaviour_workflows', $fragment['warnings'][0]['table']);
        self::assertCount(4, $db->prepared);
    }
}
