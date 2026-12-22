<?php
    $badParamKeys = ['confirm', 'escape'];

    // process submenus
if (!empty($main_menu)) {
    foreach ($main_menu as $itemKey => $item) {
        if (!empty($item['submenu'])) {
            printf('<ul id="%s" class="dropdown-content main-menu">', 'dropdown_' . $itemKey . '_' . $prefix);
            foreach ($item['submenu'] as $subItem) {
                if (!empty($subItem)) {
                    $params = isset($subItem['params']) ? array_diff_key($subItem['params'], array_flip($badParamKeys)) : [];
                    if (isset($subItem['params']['confirm'])) {
                        $params['onclick'] = sprintf('return confirm("%s");', $subItem['params']['confirm']);
                    }
                    echo '<li class="nowrap">';
                    echo $this->Html->link($subItem['title'], $subItem['url'], $params);
                    echo '</li>';
                }
            }
            print ('</ul>');
        }
    }
}
?>

<ul>
<?php
if (!empty($main_menu)) {
    foreach ($main_menu as $itemKey => $item) {
        if (!empty($item) && !empty($item['visible'])) {
            ?>
        <li>
            <?php
            // remove bad keys
            $params = isset($item['params']) ? array_diff_key($item['params'], array_flip($badParamKeys)) : [];
            if (isset($item['params']['confirm'])) {
                $params['onclick'] = sprintf('return confirm("%s");', $item['params']['confirm']);
            }
            if (isset($item['submenu'])) {
                $params['class'] = 'dropdown-trigger';
                $params['data-target'] = 'dropdown_' . $itemKey . '_' . $prefix;
                $params['escape'] = false;
                $params['url'] = '#!';
                $item['title'] .= ' <i class="material-icons right">arrow_drop_down</i>';
            }
            if (($item['method'] ?? null) === 'post') {
                echo $this->Form->postLink($item['title'], $item['url'], $item['params'] ?? []);
            } else {
                echo $this->Html->link($item['title'], empty($item['url']) ? '#' : $item['url'], $params);
            }
            ?>
        </li>
            <?php
        }
    }
}
?>
</ul>
