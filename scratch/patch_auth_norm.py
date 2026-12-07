with open('config/auth.php', 'r', encoding='utf-8') as f:
    c = f.read()

target = """        $permissions = getUserAuthorizedPermissions($userId);
        $normReqMenu = $menuCode ? str_replace(['centre', '-', '_', '/', ' '], ['center', '', '', '', ''], strtolower(trim($menuCode))) : null;

        foreach ($permissions as $p) {
            if (strcasecmp($p['permission_code'], $permissionCode) === 0) {"""

replacement = """        $permissions = getUserAuthorizedPermissions($userId);
        $normReqMenu = $menuCode ? str_replace(['centre', '-', '_', '/', ' '], ['center', '', '', '', ''], strtolower(trim($menuCode))) : null;
        $normPermCode = preg_replace('/^can_/', '', strtolower(trim($permissionCode)));

        foreach ($permissions as $p) {
            $currentPermCode = preg_replace('/^can_/', '', strtolower(trim($p['permission_code'] ?? '')));
            if ($currentPermCode === $normPermCode || strcasecmp($p['permission_code'], $permissionCode) === 0) {"""

c_norm = c.replace('\r\n', '\n')
t_norm = target.replace('\r\n', '\n')
r_norm = replacement.replace('\r\n', '\n')

if t_norm in c_norm:
    c_new = c_norm.replace(t_norm, r_norm, 1)
    with open('config/auth.php', 'w', encoding='utf-8', newline='\r\n') as f:
        f.write(c_new.replace('\n', '\r\n'))
    print("Updated config/auth.php successfully")
else:
    print("Target not found")

