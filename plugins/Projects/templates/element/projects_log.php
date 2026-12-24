<?php
    printf(
        '<span class="small">%2$s, %3$s</span><div class="truncate">%1$s</div>',
        \App\Lib\HtmlSanitizer::clean((string)$projectsLog->descript),
        $projectsLog->created,
        h((string)$user)
    );
?>
