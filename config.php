<?php
return [
    'baseUrl' => '',
    'dataUrl' => getenv('ATLAS_DATA_URL') ?: '',
    'production' => false,
    'scriptVersion' => substr(hash_file('sha256', __DIR__.'/source/assets/site.js'),0,16),
    'styleVersion' => substr(hash_file('sha256', __DIR__.'/source/assets/site.css'),0,16),
    'title' => 'CommitAtlas',
    'description' => 'Open GitHub activity rankings',
];
