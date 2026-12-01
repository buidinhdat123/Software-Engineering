# judge/security_check.py
import ast
import sys

def check_code(code):
    try:
        tree = ast.parse(code)
    except SyntaxError as e:
        return f"Lỗi cú pháp: {e}"

    # Cấm các thư viện hệ thống
    banned_modules = {'os', 'sys', 'subprocess', 'shutil', 'socket', 'urllib', 'requests', 'pathlib', 'io', 'builtins', 'importlib'}
    
    # Cấm mọi từ khóa, tên hàm, thuộc tính nguy hiểm (Bao gồm cả các chiêu lách qua __class__)
    banned_names = {
        'open', 'eval', 'exec', 'compile', 'globals', 'locals', 'vars', 'dir', 
        'getattr', 'setattr', 'delattr', '__import__', '__builtins__', 
        '__class__', '__bases__', '__subclasses__'
    }

    for node in ast.walk(tree):
        # 1. Bắt import (vd: import os)
        if isinstance(node, ast.Import):
            for alias in node.names:
                if alias.name.split('.')[0] in banned_modules:
                    return f"Lỗi bảo mật: Không được phép sử dụng thư viện '{alias.name}'"
        
        # 2. Bắt from ... import (vd: from os import system)
        elif isinstance(node, ast.ImportFrom):
            if node.module and node.module.split('.')[0] in banned_modules:
                return f"Lỗi bảo mật: Không được phép sử dụng thư viện '{node.module}'"
        
        # 3. Bắt việc sử dụng hoặc gán các từ khóa cấm (Chặn 'my_open = open')
        elif isinstance(node, ast.Name):
            if node.id in banned_names:
                return f"Lỗi bảo mật: Không được phép sử dụng từ khóa '{node.id}'"
                
        # 4. Bắt việc gọi thuộc tính ẩn (Chặn '__builtins__["open"]')
        elif isinstance(node, ast.Attribute):
            if node.attr in banned_names:
                return f"Lỗi bảo mật: Không được phép sử dụng thuộc tính '{node.attr}'"
                
    return "OK"

if __name__ == '__main__':
    if len(sys.argv) < 2:
        sys.exit(0)
    
    try:
        with open(sys.argv[1], 'r', encoding='utf-8') as f:
            code = f.read()
    except Exception:
        print("Lỗi hệ thống: Không thể đọc file code.")
        sys.exit(1)

    res = check_code(code)
    if res != "OK":
        print(res)
        sys.exit(1)
    sys.exit(0)