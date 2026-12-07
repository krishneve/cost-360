with open('test_master_management_phase2.php', 'r', encoding='utf-8') as f:
    text = f.read()

text = text.replace("<?php", "<?php\nob_implicit_flush(true);\nwhile (ob_get_level()) ob_end_flush();\n")
with open('test_master_management_phase2.php', 'w', encoding='utf-8', newline='\r\n') as f:
    f.write(text)

print("Added unbuffered flush")

