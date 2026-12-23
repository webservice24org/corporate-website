<?php
$defaults = require base_path('vendor/microweb/laravel-tiptap-editor/config/tiptap-editor.php');
return array_replace_recursive($defaults, [
    'image_upload' => ['enabled' => false],
]);
