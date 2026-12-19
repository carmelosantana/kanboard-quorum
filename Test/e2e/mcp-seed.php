<?php
// Fixture for mcp.sh: one project and people of every role, all in New York. Prints JSON.
require '/var/www/app/app/common.php';

$tokens = new Kanboard\Plugin\McpServer\Auth\TokenStore($container['db']);
$out = ['users' => [], 'tokens' => []];
$project = $out['project'] = (int) $container['projectModel']->create(['name' => 'Home']);
foreach (['manager' => 'project-manager', 'member' => 'project-member', 'viewer' => 'project-viewer', 'stranger' => '', 'boss' => ''] as $name => $role) {
    $password = bin2hex(random_bytes(8));
    $id = (int) $container['userModel']->create(['username' => $name, 'password' => $password, 'timezone' => 'America/New_York',
        'role' => $name === 'boss' ? 'app-admin' : 'app-user']);
    if ($role !== '') {
        $container['projectUserRoleModel']->addUser($project, $id, $role);
    }
    $out['users'][$name] = ['id' => $id, 'password' => $password];
    $out['tokens'][$name] = $name . ':' . $tokens->issue($id, 'live', 'write', null)['token'];
}
$out['tokens']['reader'] = 'member:' . $tokens->issue($out['users']['member']['id'], 'read', 'read', null)['token'];
echo json_encode($out);
