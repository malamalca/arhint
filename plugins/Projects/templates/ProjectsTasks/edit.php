<?php

declare(strict_types=1);

use Cake\Routing\Router;
use Projects\Lib\ProjectsFuncs;

$editForm = [
    'title_for_layout' =>
        $projectsTask->id ? __d('projects', 'Edit Task') : __d('projects', 'Add Task'),
    'form' => [
        'defaultHelper' => $this->Form,
        'lines' => [
            'form_start' => [
                'method' => 'create',
                'parameters' => ['model' => $projectsTask],
            ],
            'id' => [
                'method' => 'hidden',
                'parameters' => ['field' => 'id'],
            ],
            'user_id' => [
                'method' => 'hidden',
                'parameters' => ['user_id'],
            ],
            'project_id' => [
                'method' => 'hidden',
                'parameters' => ['project_id'],
            ],
            'referer' => [
                'method' => 'hidden',
                'parameters' => ['referer', [
                    'default' => ($redirect = $this->getRequest()->getQuery('redirect')) ?
                        Router::url($redirect, true) : null,
                ]],
            ],

            'status' => $this->getCurrentUser()->hasRole('admin') ? null : [
                'method' => 'hidden',
                'parameters' => ['field' => 'status', ['default' => 1]],
            ],
            'title' => [
                'method' => 'control',
                'parameters' => [
                    'title',
                    [
                        'type' => 'text',
                        'label' => __d('projects', 'Title') . ':',
                        'error' => __d('projects', 'Title is required.'),
                    ],
                ],
            ],
            'descript' => [
                'method' => 'control',
                'parameters' => [
                    'descript',
                    [
                        'label' => __d('projects', 'Description') . ':',
                    ],
                ],
            ],
            'assigned_user' => [
                'method' => 'control',
                'parameters' => [
                    'assigned_user_id',
                    [
                        'type' => 'select',
                        'options' => $users,
                        'empty' => __d('projects', '-- unassigned --'),
                        'label' => __d('projects', 'Assigned User') . ':',
                    ],
                ],
            ],
            'milestone' => $projectsTask->isNew() && !$milestones ? [
                'method' => 'control',
                'parameters' => [
                    'new_milestone',
                    [
                        'type' => 'text',
                        'required' => true,
                        'default' => __d('projects', 'General'),
                        'label' => __d('projects', 'Milestone (the project has none yet)') . ':',
                    ],
                ],
            ] : [
                'method' => 'control',
                'parameters' => [
                    'milestone_id',
                    [
                        'type' => 'select',
                        'options' => $milestones,
                        'label' => __d('projects', 'Milestone') . ':',
                    ],
                ],
            ],
            'status_select' => !$this->getCurrentUser()->hasRole('admin') ? null : [
                'method' => 'control',
                'parameters' => [
                    'status',
                    [
                        'type' => 'select',
                        'options' => ProjectsFuncs::getTaskStatuses(),
                        'label' => __d('projects', 'Status') . ':',
                    ],
                ],
            ],
            'submit' => [
                'method' => 'submit',
                'parameters' => [
                    'label' => __d('projects', 'Save'),
                ],
            ],
            'form_end' => [
                'method' => 'end',
                'parameters' => [],
            ],
        ],
    ],
];

echo $this->Lil->form($editForm, 'Projects.ProjectsTasks.edit');
