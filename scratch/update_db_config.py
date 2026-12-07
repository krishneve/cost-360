path = r'config/database.php'
with open(path, 'r', encoding='utf-8') as f:
    c = f.read()

# Replace connect_timeout=8 and connect_timeout=5 with connect_timeout=15
c = c.replace('connect_timeout=8', 'connect_timeout=15')
c = c.replace('connect_timeout=5', 'connect_timeout=15')
c = c.replace('PDO::ATTR_TIMEOUT => 8', 'PDO::ATTR_TIMEOUT => 15')
c = c.replace('PDO::ATTR_TIMEOUT => 5', 'PDO::ATTR_TIMEOUT => 15')

# Fix neon fallback credentials
old_user = "$curUser = (strpos($dsn, 'neon.tech') !== false && $user === 'cost360_dev') ? 'neondb_owner' : $user;"
new_user = "$curUser = (strpos($dsn, 'neon.tech') !== false) ? 'neondb_owner' : $user;"
c = c.replace(old_user, new_user)

old_pass = "$curPass = (strpos($dsn, 'neon.tech') !== false && $user === 'cost360_dev') ? 'npg_I9idbGVSE1qD' : $password;"
new_pass = "$curPass = (strpos($dsn, 'neon.tech') !== false) ? 'npg_I9idbGVSE1qD' : $password;"
c = c.replace(old_pass, new_pass)

with open(path, 'w', encoding='utf-8') as f:
    f.write(c)
print('Updated database.php successfully')

