<?php
declare(strict_types=1);

namespace App\Event;

use App\Mcp\Tool\DefinesAiBackedToolsTrait;
use ArrayObject;
use Cake\Event\Event;
use Cake\Event\EventListenerInterface;

/**
 * Tools of the MCP server for the to-do tasks of the user; the logic is that of the AI assistant tools
 * (`TasksEvents`), see `AiBackedTool`.
 */
class TasksMcpEvents implements EventListenerInterface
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
            '- Tasks: personal to-do tasks live in folders (list_task_folders); '
            . 'a new task without a folder goes to the default folder. '
            . 'These are not the tasks of a project (get_project_tasks). To assign a task use a user id from '
            . 'list_users, never a name.',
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

        $definitions = [
            $this->read(
                'list_tasks',
                'Tasks.get_tasks',
                'List to-do tasks',
                'Lists to-do tasks by due date, status, folder, author or assignee.',
                [
                    'due_date' => $text('"today", "tomorrow", "thisWeek" or YYYY-MM-DD.'),
                    'status' => ['type' => 'string', 'enum' => ['notyet', 'completed', 'all'], 'default' => 'notyet'],
                    'folder_id' => $text('Folder id.'),
                    'user_id' => $text('Author (user id).'),
                    'tasker_id' => $text('Assignee (user id).'),
                    'title' => $text('Part of the title, case-insensitive.'),
                ],
            ),
            $this->read(
                'list_task_folders',
                'Tasks.get_folders',
                'List task folders',
                'Lists the folders in which to-do tasks are organized.',
            ),
            $this->write(
                'save_task',
                'Tasks.save_task',
                'Create or update a to-do task',
                'Creates a task (no id; title required, folder_id optional) or updates the one with the given id. '
                . 'Mark it done by setting completed to the current datetime.',
                [
                    'id' => $text('Task id to update; omit to create.'),
                    'title' => $text('Title.'),
                    'folder_id' => $text('Folder id (list_task_folders).'),
                    'description' => $text('Description.'),
                    'deadline' => $text('YYYY-MM-DD or YYYY-MM-DD HH:MM:SS.'),
                    'priority' => ['type' => 'integer', 'description' => '0 normal, higher is more urgent.'],
                    'completed' => $text('Datetime YYYY-MM-DD HH:MM:SS when done; never true/false.'),
                    'tasker_id' => $text('Who must do it (user id).'),
                ],
            ),
            $this->write(
                'delete_task',
                'Tasks.delete_task',
                'Delete a to-do task',
                'Deletes a task; only tasks owned by the connected user. Cannot be undone.',
                ['id' => $text('Task id.')],
                ['id'],
                true,
            ),
        ];

        foreach ($definitions as $tool) {
            $tools->append($tool);
        }
    }
}
