#!/usr/bin/env python3
"""破壞性 migration 硬阻擋(部署關卡 CD-42 / C1.6)。

程式可以回滾,DROP COLUMN 不行。「能不能回滾」不取決於部署工具,取決於 schema 變更
是否向後相容:migration 跑完、新版程式碼還沒上之前,舊程式正在新 schema 上運行。

只檢查 up() 的內容——down() 裡的 dropColumn 是回滾路徑,本來就該長那樣。

用法:
    bin/check-migrations.sh            # 檢查 origin/main...HEAD 新增/修改的 migration
    bin/check-migrations.sh --all      # 檢查全部(稽核用)

破例(break-glass):確定欄位已無人使用、且接受這一步不可逆,在該檔內加一行
    // BREAK-GLASS: <原因> / <核准人> / <日期>
放行但留痕——破例要能被統計,不是靜靜繞過。
"""
import os
import re
import subprocess
import sys
from pathlib import Path

PATTERNS = {
    "dropColumn": "刪欄位不可逆,且舊版程式碼會立刻壞掉。改用展開/收縮:先雙寫、回填、切讀、停寫,確認無人使用後獨立排程刪除",
    "dropIfExists": "刪表不可逆。同上",
    "->drop(": "刪表不可逆。同上",
    "renameColumn": "改名等於同時刪+加,舊版程式碼讀不到。改成新增欄位 → 雙寫 → 回填 → 切讀 → 停寫 → 刪舊",
    "->rename(": "改表名同理",
    "->change()": "改型別可能縮小範圍(截斷資料),大表上多數 DB 會鎖表。需人工確認並走 break-glass",
    "truncate": "清空資料不可逆",
}

GLOB = "apps/*/database/migrations/*.php"


def changed_files(base: str) -> list[str]:
    if subprocess.run(["git", "rev-parse", "--verify", "--quiet", base],
                      capture_output=True).returncode != 0:
        print(f"warn: 找不到 {base},改為檢查全部 migration", file=sys.stderr)
        return all_files()
    out = subprocess.run(
        ["git", "diff", "--name-only", "--diff-filter=AM", f"{base}...HEAD", "--", GLOB],
        capture_output=True, text=True, check=True).stdout
    return [f for f in out.splitlines() if f]


def all_files() -> list[str]:
    return sorted(str(p) for p in Path().glob(GLOB))


def up_body(source: str) -> str:
    """取 up() 的內容(到 down() 或檔尾為止)。"""
    m = re.search(r"function\s+up\s*\(", source)
    if not m:
        return source
    rest = source[m.end():]
    d = re.search(r"function\s+down\s*\(", rest)
    return rest[: d.start()] if d else rest


def main() -> int:
    args = sys.argv[1:]
    files = all_files() if "--all" in args else changed_files(os.environ.get("BASE_REF", "origin/main"))

    if not files:
        print("no migration changes — ok")
        return 0

    failed = False
    for f in files:
        p = Path(f)
        if not p.is_file():
            continue
        source = p.read_text(encoding="utf-8", errors="replace")
        if "BREAK-GLASS" in source:
            note = next(l.strip() for l in source.splitlines() if "BREAK-GLASS" in l)
            print(f"⚠  break-glass 放行: {f}\n     {note}")
            continue
        body = up_body(source)
        for pattern, why in PATTERNS.items():
            if pattern in body:
                print(f"✗ {f} 的 up() 含破壞性變更: {pattern}\n    {why}")
                failed = True

    if failed:
        print("\n破壞性 migration 被擋下。要嘛拆成向後相容的步驟,要嘛加 BREAK-GLASS 註記並取得核准。")
        return 1

    print(f"migration 檢查通過({len(files)} 個檔案)")
    return 0


if __name__ == "__main__":
    sys.exit(main())
