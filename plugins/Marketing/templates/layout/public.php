<?php
/**
 * Plain page for recipients of e-mails (unsubscribe), without the application around it.
 *
 * @var \App\View\AppView $this
 */
?>
<!DOCTYPE html>
<html lang="sl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?= __d('marketing', 'Unsubscribe') ?></title>
    <style>
        body { font-family: -apple-system, "Segoe UI", Roboto, Arial, sans-serif; background: #f5f5f5; color: #333;
            margin: 0; padding: 40px 16px; }
        main { max-width: 520px; margin: 0 auto; background: #fff; padding: 32px; border-radius: 6px;
            box-shadow: 0 1px 3px rgba(0,0,0,.1); }
        h1 { font-size: 22px; margin-top: 0; }
        button { background: #333; color: #fff; border: 0; padding: 10px 20px; border-radius: 4px; font-size: 15px;
            cursor: pointer; }
    </style>
</head>
<body>
<main>
    <?= $this->fetch('content') ?>
</main>
</body>
</html>
