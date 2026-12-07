with open('dashboard.php', 'rb') as f:
    sample = f.read(2000)
    print("CRLF in sample:", b'\r\n' in sample)

