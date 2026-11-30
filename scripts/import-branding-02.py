#!/usr/bin/env python3
"""Import the exact package 02 verified against its committed manifest."""
import hashlib
from pathlib import Path, PurePosixPath
import re
import stat
import zipfile

ROOT=Path(__file__).resolve().parents[1]
ARCHIVE=ROOT/"brending/FiskAI-brending-02-github-import.zip"
MANIFEST=ROOT/"brending/package-02.sha256"
PREFIX="brending/originals/02/"
EXPECTED_ZIP="df60ed91d2e729319db738b9f8a7903353aeaabca5dd73eb663ea647df8f64ef"

def digest(data):
    return hashlib.sha256(data).hexdigest()

def main():
    if not ARCHIVE.is_file() or ARCHIVE.is_symlink() or ARCHIVE.stat().st_size!=15318618:
        raise ValueError("Unexpected import archive")
    if digest(ARCHIVE.read_bytes())!=EXPECTED_ZIP:
        raise ValueError("Import archive checksum mismatch")
    manifest=MANIFEST.read_bytes()
    expected={}
    original=False
    for line in manifest.decode("utf-8").splitlines():
        m=re.fullmatch(r"([0-9a-f]{64})  (.+)",line)
        if not m:raise ValueError("Invalid manifest")
        checksum,name=m.groups()
        if name=="original ZIP":
            if original:raise ValueError("Duplicate original ZIP")
            original=True
            continue
        if name in expected or PurePosixPath(name).is_absolute() or any(p in ("",".","..") for p in name.split("/")) or "\\" in name:
            raise ValueError("Unsafe manifest entry")
        expected[name]=checksum
    if not original or len(expected)!=13 or sum(n.endswith(".png") for n in expected)!=12:
        raise ValueError("Incomplete original package")
    targets={PREFIX+n:h for n,h in expected.items()}
    files={}
    with zipfile.ZipFile(ARCHIVE) as z:
        names=z.namelist()
        if len(set(names))!=len(names) or set(names)!=set(targets)|{"brending/package-02.sha256"} or z.testzip() is not None:
            raise ValueError("Unexpected archive entries")
        for entry in z.infolist():
            if entry.is_dir() or stat.S_ISLNK(entry.external_attr>>16) or entry.file_size>8*1024*1024:
                raise ValueError("Unexpected file type or size")
            data=z.read(entry)
            if entry.filename=="brending/package-02.sha256":
                if data!=manifest:raise ValueError("Manifest differs from committed original")
            elif digest(data)!=targets[entry.filename]:
                raise ValueError("Original checksum mismatch: "+entry.filename)
            else:files[entry.filename]=data
    # Check every destination before modifying any files.
    for name,data in files.items():
        dest=ROOT/name
        if any(p.is_symlink() for p in [dest,*dest.parents] if p!=ROOT.parent) or (dest.exists() and (not dest.is_file() or dest.read_bytes()!=data)):
            raise ValueError("Conflicting destination: "+name)
    existing=ROOT/PREFIX
    if existing.exists() and any(p.is_file() and p.relative_to(ROOT).as_posix() not in files for p in existing.rglob("*")):
        raise ValueError("Unexpected original files")
    for name,data in files.items():
        dest=ROOT/name
        dest.parent.mkdir(parents=True,exist_ok=True)
        if not dest.exists():dest.write_bytes(data)
    for name,checksum in targets.items():
        if digest((ROOT/name).read_bytes())!=checksum:raise ValueError("Post-write verification failed")
    ARCHIVE.unlink()
    print("Verified 13 original entries; removed transfer archive from checkout.")

if __name__=="__main__":main()
