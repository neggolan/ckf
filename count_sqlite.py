import sqlite3

conn = sqlite3.connect('database/database.sqlite')
cursor = conn.cursor()

tables = ['users', 'cars', 'bookings', 'payment_methods', 'notifications']

for table in tables:
    cursor.execute(f"SELECT COUNT(*) FROM {table}")
    count = cursor.fetchone()[0]
    print(f"{table}: {count}")

conn.close()