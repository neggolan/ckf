import re

with open('database/dump.sql', 'r') as f:
    content = f.read()

# Replace autoincrement with AUTO_INCREMENT
content = re.sub(r'`(\w+)` integer primary key autoincrement not null', r'`\1` int(11) NOT NULL AUTO_INCREMENT PRIMARY KEY', content)

# Remove CHECK constraints
content = re.sub(r' check \([^)]+\)', '', content)

# Fix foreign keys: foreign key(`user_id`) references `users`(`id`) on delete cascade → CONSTRAINT fk_user_id FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
# But since it's inline, MySQL supports inline foreign keys.

# Actually, SQLite foreign keys are similar, but MySQL requires the table to be InnoDB.

# For now, keep as is, but ensure ENGINE=InnoDB

# Add ENGINE=InnoDB to CREATE TABLE
content = re.sub(r'(CREATE TABLE [^;]+);', r'\1 ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;', content)

# Remove SET FOREIGN_KEY_CHECKS if not needed, but keep for safety.

with open('database/dump_clean.sql', 'w') as f:
    f.write(content)