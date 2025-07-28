<?php

$enums = glob('build/*.enums.php');

foreach($enums as $filename)
    include $filename;

xdebug_break();
