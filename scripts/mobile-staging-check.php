<?php

// CLI only. No migration, account or token writes.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (!$app->environment('staging')) {
    fwrite(STDERR, "Expected staging.\n"); exit(1);
}
$ok = true;
foreach (['users' => ['id','email','password','role','verified'], 'drivers' => ['user_id']] as $table => $fields) {
    $missing = array_diff($fields, Illuminate\Support\Facades\Schema::getColumnListing($table));
    echo $table.' '.($missing ? 'missing '.implode(', ', $missing) : 'OK').PHP_EOL;
    $ok = $ok && !$missing;
}
if (!$ok) { exit(1); }
foreach (['agent','driver'] as $role) {
    $ids = array_filter(config('mobile_staging.'.$role, []), 'ctype_digit');
    $users = Illuminate\Support\Facades\DB::table('users')->whereIn('id', $ids)->where('verified', 1);
    if ($role === 'driver') {
        $users->where('role', 5)->whereIn('id', function ($query) {
            $query->select('user_id')->from('drivers');
        });
    }
    $ready = !empty($ids) ? $users->exists() : false;
    echo $role.($ready ? ' eligible' : ' needs an approved test account').PHP_EOL;
    $ok = $ok && $ready;
}
$migrator = $app->make('migrator');
$paths = array_merge([$app->databasePath('migrations')], $migrator->paths());
$pending = array_diff(array_keys($migrator->getMigrationFiles($paths)), $migrator->getRepository()->getRan());
echo 'Pending registered migrations '.count($pending).PHP_EOL;
foreach ($pending as $migration) {
    echo $migration.PHP_EOL;
}
exit($ok && !$pending ? 0 : 1);
