import os
import re

directories = [
    'g:\\work\\Random\\pos-app\\backend\\app\\Http',
    'g:\\work\\Random\\pos-app\\backend\\app\\Jobs',
    'g:\\work\\Random\\pos-app\\backend\\app\\Models',
    'g:\\work\\Random\\pos-app\\backend\\app\\Observers',
    'g:\\work\\Random\\pos-app\\backend\\tests\\Feature',
]

def refactor_content(content, filepath):
    filename = os.path.basename(filepath)
    
    # 1. Replace ->id with ->uid (but watch out for session id or other things if any, usually not model property)
    content = re.sub(r'->id\b', '->uid', content)
    
    # 2. Replace _id with _uid for all foreign keys except offline_id and tokenable_id
    # We use a negative lookahead/lookbehind or filter via callback
    def replace_fk(match):
        full_word = match.group(0)
        prefix = match.group(1)
        if prefix in ['offline', 'tokenable']:
            return full_word
        return prefix + '_uid'
        
    content = re.sub(r'\b(\w+)_id\b', replace_fk, content)
    
    # 3. Replace 'id' and "id" keys with 'uid' and "uid"
    # But skip it if the filename is related to sessions or personal_access_tokens (though these files aren't usually modified)
    # Also watch out for 'id' inside assertDatabaseHas, exists:..., validation rules, JSON paths
    
    # Let's replace 'id' / "id" if they are standalone array keys or JSON paths:
    # E.g. 'id' =>, "id" =>, 'exists:...,id', "exists:...,id", 'data.id', "data.id"
    # Also: 'id' in ['id', 'required'] or validation arrays
    content = re.sub(r'\'id\'\s*=>', "'uid' =>", content)
    content = re.sub(r'\"id\"\s*=>', '"uid" =>', content)
    content = re.sub(r'\'id\'\s*=>', "'uid' =>", content)
    
    # Validation rules exists:table,id
    def replace_exists(match):
        table = match.group(1)
        return f'exists:{table},uid'
    content = re.sub(r'exists:(\w+),id', replace_exists, content)
    
    # JSON path assertions 'data.id'
    content = re.sub(r'data\.id\b', 'data.uid', content)
    content = re.sub(r'data\.\*\.id\b', 'data.*.uid', content)
    
    # Assertions on database column name 'id'
    # e.g. ->assertDatabaseHas('users', ['id' => ...]) -> should be 'uid'
    # Since we replaced 'id' =>, this is already covered!
    
    return content

for directory in directories:
    for root, _, files in os.walk(directory):
        for file in files:
            if file.endswith('.php'):
                filepath = os.path.join(root, file)
                with open(filepath, 'r', encoding='utf-8') as f:
                    old_content = f.read()
                
                new_content = refactor_content(old_content, filepath)
                
                if old_content != new_content:
                    with open(filepath, 'w', encoding='utf-8') as f:
                        f.write(new_content)
                    print(f"Refactored: {filepath}")

print("Refactoring complete!")
