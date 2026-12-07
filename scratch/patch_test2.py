with open('test_master_management_phase2.php', 'r', encoding='utf-8') as f:
    text = f.read()

text = text.replace("    require_once __DIR__ . '/dashboard.php';\n", "")
with open('test_master_management_phase2.php', 'w', encoding='utf-8', newline='\r\n') as f:
    f.write(text)

print("Updated test A3")

