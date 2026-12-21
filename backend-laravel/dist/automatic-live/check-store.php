<?php
require getcwd().'/vendor/autoload.php';
require getcwd().'/dist/automatic-live/app/Services/Catalog/LocalizedSearchCatalog.php';
require __DIR__.'/app/Providers/AppServiceProvider.php';
require __DIR__.'/app/Http/Controllers/Panel/AutomaticCommandController.php';
foreach(glob(__DIR__.'/app/Http/Controllers/*.php') as $file) require $file;

