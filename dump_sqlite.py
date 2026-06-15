import sqlite3
import sys

# Connect to SQLite database
conn = sqlite3.connect('database/database.sqlite')
cursor = conn.cursor()

# Get all table names
cursor.execute("SELECT name FROM sqlite_master WHERE type='table';")
tables = cursor.fetchall()

# Open dump file
with open('database/dump.sql', 'w') as f:
    f.write("SET FOREIGN_KEY_CHECKS=0;\n")
    for table in tables:
        table_name = table[0]
        if table_name.startswith('sqlite_'):
            continue
        # Get CREATE TABLE statement
        cursor.execute(f"SELECT sql FROM sqlite_master WHERE type='table' AND name='{table_name}';")
        create_sql = cursor.fetchone()[0]
        # Convert to MySQL syntax
        create_sql = create_sql.replace('AUTOINCREMENT', 'AUTO_INCREMENT')
        create_sql = create_sql.replace('"', '`')
        f.write(create_sql + ";\n")
        
        # Get data
        cursor.execute(f"SELECT * FROM {table_name};")
        rows = cursor.fetchall()
        if rows:
            # Get column names
            cursor.execute(f"PRAGMA table_info({table_name});")
            columns = [col[1] for col in cursor.fetchall()]
            for row in rows:
                values = []
                for val in row:
                    if val is None:
                        values.append('NULL')
                    elif isinstance(val, str):
                        values.append(f"'{val.replace(chr(39), chr(39)*2)}'")
                    elif isinstance(val, bool):
                        values.append('1' if val else '0')
                    else:
                        values.append(str(val))
                f.write(f"INSERT INTO `{table_name}` ({', '.join(f'`{c}`' for c in columns)}) VALUES ({', '.join(values)});\n")
    f.write("SET FOREIGN_KEY_CHECKS=1;\n")

conn.close()