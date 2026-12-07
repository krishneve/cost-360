with open('test_master_management_phase2.php', 'r', encoding='utf-8') as f:
    text = f.read()

# Make sure all closures that use $custPdo1 also use $userContext where needed
text = text.replace("function() use ($custPdo1) {", "function() use ($custPdo1, $userContext) {")

with open('test_master_management_phase2.php', 'w', encoding='utf-8', newline='\r\n') as f:
    f.write(text)

print("Updated closures with userContext")

