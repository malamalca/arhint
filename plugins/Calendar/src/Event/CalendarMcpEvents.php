<?php
declare(strict_types=1);

namespace Calendar\Event;

use App\Mcp\Tool\DefinesAiBackedToolsTrait;
use ArrayObject;
use Cake\Event\Event;
use Cake\Event\EventListenerInterface;

/**
 * Tools of the MCP server for the calendar of the user; the logic is that of the AI assistant tools
 * (`CalendarAIToolsEvents`), see `AiBackedTool`.
 */
class CalendarMcpEvents implements EventListenerInterface
{
    use DefinesAiBackedToolsTrait;

    /**
     * @return array<string, mixed>
     */
    public function implementedEvents(): array
    {
        return [
            'App.Mcp.tools' => 'mcpTools',
            'App.Mcp.instructions' => 'mcpInstructions',
        ];
    }

    /**
     * @param \Cake\Event\Event $event Event.
     * @param \ArrayObject $instructions Lines of the instructions.
     * @return void
     */
    public function mcpInstructions(Event $event, ArrayObject $instructions): void
    {
        $instructions->append(
            '- Calendar: events belong to the connected user. Ask the user for a missing start or end '
            . 'instead of guessing; an all-day event takes dates without a time.',
        );
    }

    /**
     * @param \Cake\Event\Event $event Event.
     * @param \ArrayObject $tools List of tools.
     * @return void
     */
    public function mcpTools(Event $event, ArrayObject $tools): void
    {
        $text = fn(string $what): array => ['type' => 'string', 'description' => $what];
        $when = 'YYYY-MM-DD HH:MM:SS, or YYYY-MM-DD for an all-day event.';

        $definitions = [
            $this->read(
                'search_events',
                'Calendar.search_events',
                'Search calendar events',
                'Lists events of the user in an optional period: id, title, dat_start, dat_end, all_day, '
                . 'location, reminder, view_url.',
                [
                    'from' => $text('Events ending on or after this date, YYYY-MM-DD.'),
                    'to' => $text('Events starting on or before this date, YYYY-MM-DD.'),
                    'title' => $text('Part of the title.'),
                    'location' => $text('Part of the location.'),
                    'all_day' => ['type' => 'boolean', 'description' => 'true only all-day, false only timed.'],
                ],
            ),
            $this->read(
                'get_event',
                'Calendar.get_event',
                'Get a calendar event',
                'Full event: title, period, location, body, reminder.',
                ['id' => $text('Event id.')],
                ['id'],
            ),
            $this->read(
                'get_upcoming_events',
                'Calendar.get_upcoming_events',
                'Upcoming events',
                'Events of the user in the next days from today.',
                ['days' => ['type' => 'integer', 'description' => 'Days ahead, default 7.', 'minimum' => 1]],
            ),
            $this->read(
                'get_events_for_date',
                'Calendar.get_events_for_date',
                'Events on a date',
                'All events of the user on one date.',
                ['date' => $text('YYYY-MM-DD.')],
                ['date'],
            ),
            $this->write(
                'create_event',
                'Calendar.create_event',
                'Create a calendar event',
                'Creates an event for the connected user.',
                [
                    'title' => $text('Title.'),
                    'dat_start' => $text('Start, ' . $when),
                    'dat_end' => $text('End, ' . $when),
                    'all_day' => ['type' => 'boolean', 'default' => false],
                    'location' => $text('Location.'),
                    'body' => $text('Notes (HTML allowed).'),
                    'reminder' => ['type' => 'integer', 'description' => 'Minutes before the event.'],
                ],
                ['title', 'dat_start', 'dat_end'],
            ),
            $this->write(
                'update_event',
                'Calendar.update_event',
                'Update a calendar event',
                'Changes an event of the connected user (only the given fields).',
                [
                    'id' => $text('Event id.'),
                    'title' => $text('Title.'),
                    'dat_start' => $text('Start, ' . $when),
                    'dat_end' => $text('End, ' . $when),
                    'all_day' => ['type' => 'boolean'],
                    'location' => $text('Location.'),
                    'body' => $text('Notes (HTML allowed).'),
                    'reminder' => ['type' => 'integer', 'description' => 'Minutes before the event.'],
                ],
                ['id'],
            ),
            $this->write(
                'delete_event',
                'Calendar.delete_event',
                'Delete a calendar event',
                'Deletes an event of the connected user. Cannot be undone.',
                ['id' => $text('Event id.')],
                ['id'],
                true,
            ),
        ];

        foreach ($definitions as $tool) {
            $tools->append($tool);
        }
    }
}
