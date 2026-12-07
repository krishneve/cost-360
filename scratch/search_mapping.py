with open('dashboard.php', 'r', encoding='utf-8') as f:
    lines = f.readlines()

for i, l in enumerate(lines):
    if "mapping" in l.lower() and ("case" in l.lower() or "page" in l.lower()):
        print(f"{i+1}: {l.strip()[:100]}")

