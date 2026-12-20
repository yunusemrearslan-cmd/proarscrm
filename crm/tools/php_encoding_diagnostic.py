#!/usr/bin/env python3
"""
Proars CRM - Encoding Diagnostic Script

Scans all PHP files for mojibake (encoding corruption) markers.
Common markers: Â, Ã, Ä, Å (single-byte chars misinterpreted as UTF-8).

Usage: python3 php_encoding_diagnostic.py
Output: Only files/columns with issues, showing a small sample of bad text.
"""

import os
import sys
import re

# Mooribake markers: single-byte chars misinterpreted as UTF-8
MARKER_PATTERN = re.compile(r'[ÂÃÄÅ]')

PHP_EXT = '.php'
IGNORE_DIRS = {'vendor', '.git', 'node_modules'}


def scan_file(filepath):
    """Scan a single PHP file for mojibake markers. Return list of (line_no, sample) tuples."""
    issues = []
    try:
        with open(filepath, 'r', encoding='utf-8', errors='replace') as f:
            text = f.read()
        lines = text.split('\n')
        for line_no, line in enumerate(lines, 1):
            if MARKER_PATTERN.search(line):
                marker_pos = MARKER_PATTERN.search(line).start()
                start = max(0, marker_pos - 20)
                end = min(len(line), marker_pos + 60)
                sample = line[start:end].replace('\n', ' ').replace('\r', ' ')
                issues.append((line_no, sample))
    except Exception as e:
        issues.append(('ERROR', str(e)))
    return issues


def main():
    root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
    php_dir = os.path.join(root, 'CRM')

    if not os.path.isdir(php_dir):
        print(f"Error: Expected CRM directory at {php_dir}")
        sys.exit(1)

    print(f"Scanning PHP files in: {php_dir}\n")

    total_files = 0
    total_issues = 0
    files_with_issues = []

    for dirpath, dirnames, filenames in os.walk(php_dir):
        dirnames[:] = [d for d in dirnames if d not in IGNORE_DIRS]
        for filename in filenames:
            if filename.endswith(PHP_EXT):
                total_files += 1
                filepath = os.path.join(dirpath, filename)
                issues = scan_file(filepath)
                if issues:
                    files_with_issues.append((filepath, issues))
                    total_issues += len(issues)

    print(f"=== Summary ===")
    print(f"Total PHP files scanned: {total_files}")
    print(f"Files with encoding issues: {len(files_with_issues)}")
    print(f"Total issue instances: {total_issues}\n")

    if not files_with_issues:
        print("No mojibake markers found. All files appear clean.")
        return

    print(f"=== Files with encoding issues ===")
    for filepath, issues in files_with_issues:
        rel_path = os.path.relpath(filepath, root)
        print(f"\n--- {rel_path} ---")
        for line_no, sample in issues:
            print(f"  Line {line_no}: ...{sample}...")

    print(f"\n=== Recommendations ===")
    print("1. Check files with 'Â', 'Ã', 'Ä', 'Å' - likely Windows-1252 read as UTF-8")
    print("2. Fix by re-encoding affected columns from UTF-8 to source encoding and back")
    print("3. Run this script after any database dump imports or text file modifications")


if __name__ == '__main__':
    main()