path = 'test_master_apis_http.php'
with open(path, 'r', encoding='utf-8') as f:
    c = f.read()
c = c.replace("str_replace('\\', '/'", "str_replace('\\\\', '/'")
c = c.replace('C:\\xampp', 'C:\\\\xampp')
with open(path, 'w', encoding='utf-8') as f:
    f.write(c)
print('Fixed backslashes')

