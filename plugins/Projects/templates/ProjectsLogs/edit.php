<?php
use Cake\Routing\Router;
/**
 * This is admin_edit template file.
 */

$editForm = [
    'title_for_layout' =>
        h($project->getName()) . ' :: ' .
        ($projectsLog->id ? __d('projects', 'Edit Log') : __d('projects', 'Add Log')),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => [
                'method' => 'create',
                'parameters' => ['model' => $projectsLog, ['idPrefix' => 'projects-logs', 'type' => 'file']],
            ],
            'id' => [
                'method' => 'hidden',
                'parameters' => ['id'],
            ],
            'referer' => [
                'method' => 'hidden',
                'parameters' => ['redirect', ['default' => Router::url($this->getRequest()->referer(), true)]],
            ],
            'model' => [
                'method' => 'hidden',
                'parameters' => ['model'],
            ],
            'action' => [
                'method' => 'hidden',
                'parameters' => ['action'],
            ],
            'foreign_id' => [
                'method' => 'hidden',
                'parameters' => ['foreign_id'],
            ],
            'user_id' => [
                'method' => 'hidden',
                'parameters' => ['user_id'],
            ],

            'descript' => [
                'method' => 'textarea',
                'parameters' => [
                    'descript',
                    [
                        'id' => 'projects-logs-descript',
                    ],
                ],
            ],
            'submit' => [
                'method' => 'button',
                'parameters' => [
                    __d('projects', 'Save'),
                    ['type' => 'submit'],
                ],
            ],
            'form_end' => [
                'method' => 'end',
            ],
        ],
    ],
];
echo $this->Lil->form($editForm, 'Projects.ProjectsLogs.edit');
echo $this->element('richtext_editor', ['fieldId' => 'projects-logs-descript']);
