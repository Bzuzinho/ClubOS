"""Stage only imported PDFs and verify against the isolated PostgreSQL restore."""
import hashlib
import json
import os
from pathlib import Path
import shutil
import stat
import sys

PREFIX = "private/imports/receipts/batches/"


def pdf_files(base):
    root = Path(base)
    for part in PREFIX.rstrip("/").split("/"):
        root = root / part
        if root.is_symlink():
            raise ValueError("unexpected link")
    if not root.exists():
        return
    if not root.is_dir():
        raise ValueError("invalid batch directory")
    for folder, dirs, names, descriptor in os.fwalk(root, follow_symlinks=False):
        if any(os.path.islink(Path(folder) / name) for name in dirs):
            raise ValueError("linked folder")
        for name in names:
            if not name.lower().endswith(".pdf"):
                continue
            with os.fdopen(os.open(name, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK,
                                   dir_fd=descriptor), "rb") as stream:
                info = os.fstat(stream.fileno())
                if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1:
                    raise ValueError("invalid PDF file")
                yield str((Path(folder) / name).relative_to(base)), stream


def stage(base, dest):
    count = 0
    dest.mkdir(mode=0o700)
    for relative, stream in pdf_files(base):
        path = dest / relative
        path.parent.mkdir(parents=True, exist_ok=True)
        with path.open("xb") as target:
            shutil.copyfileobj(stream, target)
        count += 1
    return count


def verify(dest, rows, expected):
    if not dest.is_dir() or dest.is_symlink():
        raise ValueError("missing receipt directory")
    hashes = {}
    for relative, stream in pdf_files(dest):
        digest = hashlib.sha256()
        for block in iter(lambda: stream.read(1024 * 1024), b""):
            digest.update(block)
        hashes[relative] = digest.hexdigest()
    if len(hashes) != expected:
        raise ValueError("unexpected PDF count")
    checked = 0
    for line in rows:
        path, digest = json.loads(line)
        if path not in hashes or hashes[path] != digest:
            raise ValueError("missing or changed original")
        checked += 1
    return checked


if __name__ == "__main__":
    try:
        os.umask(0o077)
        if sys.argv[1] == "stage":
            print(stage(Path(sys.argv[2]), Path(sys.argv[3])))
        elif sys.argv[1] == "verify":
            print(verify(Path(sys.argv[2]), sys.stdin, int(sys.argv[3])))
        else:
            raise ValueError("invalid action")
    except (OSError, ValueError, TypeError, IndexError):
        sys.exit("Falha na cópia ou verificação dos recibos privados. Rever o arquivo em ambiente isolado.")
