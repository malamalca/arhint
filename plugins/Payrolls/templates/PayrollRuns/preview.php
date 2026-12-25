<?php
/** @var \Payrolls\Model\Entity\PayrollRun $run */
$this->assign('title', h($run->title));
$path = $this->getRequest()->getUri()->getPath();
$this->set('main_menu', [
    'back' => [
        'visible' => true,
        'title' => '<< ' . __('Back'),
        'url' => ['action' => 'view', $run->id],
    ],
    'download' => [
        'visible' => true,
        'title' => __('Download'),
        'url' => $path . '?pdf=download',
    ],
]);
?>
<iframe title="<?= h($run->title) ?>" src="<?= h($path) ?>?pdf=inline"
    style="width:100%;height:calc(100vh - 7rem);border:0"></iframe>
