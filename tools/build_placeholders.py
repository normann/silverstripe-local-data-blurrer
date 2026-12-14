#!/usr/bin/env python3
"""
Regenerates placeholders/placeholder.<ext>: the smallest valid file for every extension
Silverstripe allows by default (File.allowed_extensions), plus a few other common ones.

Needs: Pillow, ffmpeg, LibreOffice (soffice). The generated files are committed, so this only
needs to run when you want to add or change a placeholder:

    python3 tools/build_placeholders.py
"""
import gzip
import bz2
import io
import os
import shutil
import struct
import subprocess
import sys
import tarfile
import tempfile
import zipfile

from PIL import Image

TEXT = "Placeholder file"
ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = os.path.join(ROOT, "placeholders")
FIXED_TIME = (2000, 1, 1, 0, 0, 0)


def write(ext, data):
    name = "placeholder" + ("." + ext if ext else "")
    with open(os.path.join(OUT, name), "wb") as fh:
        fh.write(data if isinstance(data, bytes) else data.encode())


def zip_bytes(files, stored_first=None):
    buf = io.BytesIO()
    with zipfile.ZipFile(buf, "w", zipfile.ZIP_DEFLATED) as zf:
        if stored_first:
            info = zipfile.ZipInfo(stored_first[0], FIXED_TIME)
            zf.writestr(info, stored_first[1], compress_type=zipfile.ZIP_STORED)
        for path, content in files:
            zf.writestr(zipfile.ZipInfo(path, FIXED_TIME), content, compress_type=zipfile.ZIP_DEFLATED)
    return buf.getvalue()


# ---------------------------------------------------------------- text-based
def text_formats():
    for ext in ["", "txt", "brf", "md", "css", "js"]:
        write(ext, TEXT + "\n")
    write("csv", "placeholder\n" + TEXT + "\n")
    write("rtf", "{\\rtf1 " + TEXT + "}")
    write("json", '{"placeholder":"' + TEXT + '"}')
    write("xml", '<?xml version="1.0"?><placeholder>' + TEXT + "</placeholder>")
    write("html", "<!DOCTYPE html><title>" + TEXT + "</title><p>" + TEXT)
    write("htm", "<!DOCTYPE html><title>" + TEXT + "</title><p>" + TEXT)
    write("kml", '<?xml version="1.0"?><kml xmlns="http://www.opengis.net/kml/2.2"><Document><name>'
          + TEXT + "</name></Document></kml>")
    write("gpx", '<?xml version="1.0"?><gpx version="1.1" creator="placeholder" '
          'xmlns="http://www.topografix.com/GPX/1/1"/>')
    write("svg", '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>')
    # RealAudio metadata files are plain-text playlists
    write("ram", "placeholder.ra\n")


def pdf():
    stream = "BT /F1 12 Tf 10 10 Td (" + TEXT + ") Tj ET"
    objs = [
        "<</Type/Catalog/Pages 2 0 R>>",
        "<</Type/Pages/Kids[3 0 R]/Count 1>>",
        "<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 40]/Contents 4 0 R/Resources<</Font<</F1 5 0 R>>>>>>",
        "<</Length %d>>stream\n%s\nendstream" % (len(stream), stream),
        "<</Type/Font/Subtype/Type1/BaseFont/Helvetica>>",
    ]
    out = "%PDF-1.4\n"
    offsets = []
    for i, obj in enumerate(objs, 1):
        offsets.append(len(out))
        out += "%d 0 obj\n%s\nendobj\n" % (i, obj)
    xref = len(out)
    out += "xref\n0 %d\n0000000000 65535 f \n" % (len(objs) + 1)
    out += "".join("%010d 00000 n \n" % o for o in offsets)
    out += "trailer<</Size %d/Root 1 0 R>>\nstartxref\n%d\n%%%%EOF\n" % (len(objs) + 1, xref)
    write("pdf", out)


# ---------------------------------------------------------------- Office Open XML (hand-made, minimal)
CT = '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">' \
     '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>' \
     '<Default Extension="xml" ContentType="application/xml"/>%s</Types>'
RELS = '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">%s</Relationships>'
OFFICE_DOC = "http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument"


def docx(ext, main_type):
    document = '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">' \
               '<w:body><w:p><w:r><w:t>' + TEXT + '</w:t></w:r></w:p></w:body></w:document>'
    write(ext, zip_bytes([
        ("[Content_Types].xml", CT % ('<Override PartName="/word/document.xml" ContentType="%s"/>' % main_type)),
        ("_rels/.rels", RELS % ('<Relationship Id="rId1" Type="%s" Target="word/document.xml"/>' % OFFICE_DOC)),
        ("word/document.xml", document),
    ]))


def xlsx(ext, main_type):
    workbook = '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" ' \
               'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' \
               '<sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>'
    sheet = '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' \
            '<sheetData><row r="1"><c r="A1" t="inlineStr"><is><t>' + TEXT + '</t></is></c></row></sheetData></worksheet>'
    write(ext, zip_bytes([
        ("[Content_Types].xml", CT % (
            '<Override PartName="/xl/workbook.xml" ContentType="%s"/>' % main_type
            + '<Override PartName="/xl/worksheets/sheet1.xml" '
              'ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>')),
        ("_rels/.rels", RELS % ('<Relationship Id="rId1" Type="%s" Target="xl/workbook.xml"/>' % OFFICE_DOC)),
        ("xl/workbook.xml", workbook),
        ("xl/_rels/workbook.xml.rels", RELS % (
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" '
            'Target="worksheets/sheet1.xml"/>')),
        ("xl/worksheets/sheet1.xml", sheet),
    ]))


# ---------------------------------------------------------------- LibreOffice conversions
LO_PROFILE = """<?xml version="1.0" encoding="UTF-8"?>
<oor:items xmlns:oor="http://openoffice.org/2001/registry" xmlns:xs="http://www.w3.org/2001/XMLSchema">
<item oor:path="/org.openoffice.Office.Common/Save/Document"><prop oor:name="GenerateThumbnail" oor:op="fuse"><value>false</value></prop></item>
</oor:items>
"""


def soffice(source_ext, source_data, target, filter_name=None):
    with tempfile.TemporaryDirectory() as tmp:
        # No embedded preview thumbnail (it made a 1-slide .ppt ~450 KB)
        profile = os.path.join(tmp, ".config", "libreoffice", "4", "user")
        os.makedirs(profile)
        with open(os.path.join(profile, "registrymodifications.xcu"), "w") as fh:
            fh.write(LO_PROFILE)
        src = os.path.join(tmp, "placeholder." + source_ext)
        with open(src, "wb") as fh:
            fh.write(source_data.encode() if isinstance(source_data, str) else source_data)
        convert = target + (":" + filter_name if filter_name else "")
        subprocess.run(["soffice", "--headless", "--convert-to", convert, "--outdir", tmp, src],
                       check=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                       env={**os.environ, "HOME": tmp})
        with open(os.path.join(tmp, "placeholder." + target), "rb") as fh:
            return fh.read()


def minimal_odp():
    """Hand-made one-slide OpenDocument presentation (also the source for ppt/pptx/potx)."""
    content = (
        '<?xml version="1.0" encoding="UTF-8"?><office:document-content'
        ' xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"'
        ' xmlns:draw="urn:oasis:names:tc:opendocument:xmlns:drawing:1.0"'
        ' xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"'
        ' xmlns:svg="urn:oasis:names:tc:opendocument:xmlns:svg-compatible:1.0"'
        ' xmlns:presentation="urn:oasis:names:tc:opendocument:xmlns:presentation:1.0" office:version="1.2">'
        '<office:body><office:presentation><draw:page draw:name="page1">'
        '<draw:frame svg:width="20cm" svg:height="2cm" svg:x="1cm" svg:y="1cm"><draw:text-box><text:p>'
        + TEXT + '</text:p></draw:text-box></draw:frame></draw:page></office:presentation></office:body>'
        '</office:document-content>'
    )
    manifest = (
        '<?xml version="1.0" encoding="UTF-8"?><manifest:manifest'
        ' xmlns:manifest="urn:oasis:names:tc:opendocument:xmlns:manifest:1.0" manifest:version="1.2">'
        '<manifest:file-entry manifest:full-path="/" manifest:media-type="application/vnd.oasis.opendocument.presentation"/>'
        '<manifest:file-entry manifest:full-path="content.xml" manifest:media-type="text/xml"/></manifest:manifest>'
    )
    return zip_bytes([("content.xml", content), ("META-INF/manifest.xml", manifest)],
                     stored_first=("mimetype", "application/vnd.oasis.opendocument.presentation"))


def office_legacy():
    write("doc", soffice("txt", TEXT, "doc", "MS Word 97"))
    write("xls", soffice("csv", TEXT + "\n", "xls", "MS Excel 97"))
    odp = minimal_odp()
    write("odp", odp)
    ppt = rebuild_ole(soffice("odp", odp, "ppt", "MS PowerPoint 97"))
    write("ppt", ppt)
    write("pps", ppt)  # same binary format; .pps just opens as a slideshow
    write("pptx", soffice("odp", odp, "pptx", "Impress MS PowerPoint 2007 XML"))
    write("potx", soffice("odp", odp, "potx", "Impress Office Open XML Template"))
    write("odt", soffice("txt", TEXT, "odt"))
    write("ods", soffice("csv", TEXT + "\n", "ods"))



# ---------------------------------------------------------------- OLE (compound file) rewriting
def rebuild_ole(data, drop=("\x05SummaryInformation",)):
    """
    Re-write a flat OLE2 compound file (as legacy .ppt/.doc/.xls are) without the given streams.
    Used to drop the ~450 KB preview thumbnail LibreOffice embeds in .ppt files; the summary
    information stream is optional.
    """
    import olefile

    ole = olefile.OleFileIO(io.BytesIO(data))
    root_clsid = ole.root.clsid
    streams = []
    for path in ole.listdir(streams=True, storages=True):
        if len(path) != 1:
            raise ValueError("only flat compound files are supported")
        name = path[0]
        if name in drop:
            continue
        streams.append((name, ole.openstream(name).read()))
    ole.close()

    SECTOR, MINI, CUTOFF = 512, 64, 4096
    FREE, END, FATSECT = 0xFFFFFFFF, 0xFFFFFFFE, 0xFFFFFFFD
    fat, sectors = [], []

    def add_chain(blob):
        count = max(1, -(-len(blob) // SECTOR))
        start = len(fat)
        for i in range(count):
            fat.append(start + i + 1 if i < count - 1 else END)
            sectors.append(blob[i * SECTOR:(i + 1) * SECTOR].ljust(SECTOR, b"\0"))
        return start

    entries = []  # name, start, size
    mini_stream, minifat = b"", []
    for name, blob in streams:
        if len(blob) == 0:
            entries.append((name, END, 0))
        elif len(blob) < CUTOFF:
            count = -(-len(blob) // MINI)
            start = len(minifat)
            minifat += [start + i + 1 if i < count - 1 else END for i in range(count)]
            mini_stream += blob.ljust(count * MINI, b"\0")
            entries.append((name, start, len(blob)))
        else:
            entries.append((name, add_chain(blob), len(blob)))
    root_start = add_chain(mini_stream) if mini_stream else END
    minifat_start = add_chain(b"".join(struct.pack("<I", x) for x in minifat)) if minifat else END

    # Directory: root + streams as a balanced binary tree ordered by (length, upper-case name)
    order = sorted(range(len(entries)), key=lambda i: (len(entries[i][0]), entries[i][0].upper()))
    left, right = {}, {}

    def build(ids):
        if not ids:
            return FREE
        mid = len(ids) // 2
        node = ids[mid] + 1  # directory index (0 = root)
        left[node], right[node] = build(ids[:mid]), build(ids[mid + 1:])
        return node

    child = build(order)

    def dir_entry(name, kind, l, r, c, clsid, start, size):
        raw = name.encode("utf-16-le") + b"\0\0"
        clsid_bytes = bytes(16)
        if clsid:
            import uuid
            clsid_bytes = uuid.UUID(clsid).bytes_le
        return (raw.ljust(64, b"\0") + struct.pack("<HBB", len(raw), kind, 1) + struct.pack("<III", l, r, c)
                + clsid_bytes + struct.pack("<I", 0) + bytes(16) + struct.pack("<IQ", start, size))

    directory = [dir_entry("Root Entry", 5, FREE, FREE, child, root_clsid, root_start, len(mini_stream))]
    for i, (name, start, size) in enumerate(entries, 1):
        directory.append(dir_entry(name, 2, left[i], right[i], FREE, None, start, size))
    empty_entry = bytes(66) + struct.pack("<BB", 0, 0) + struct.pack("<III", FREE, FREE, FREE) + bytes(48)
    while len(directory) % 4:
        directory.append(empty_entry)
    dir_start = add_chain(b"".join(directory))

    # FAT sectors (marked FATSECT) go last
    n_fat = 1
    while (len(fat) + n_fat) > n_fat * (SECTOR // 4):
        n_fat += 1
    fat_start = len(fat)
    fat += [FATSECT] * n_fat
    fat += [FREE] * (n_fat * (SECTOR // 4) - len(fat))
    fat_bytes = b"".join(struct.pack("<I", x) for x in fat)
    for i in range(n_fat):
        sectors.append(fat_bytes[i * SECTOR:(i + 1) * SECTOR])
    if n_fat > 109:
        raise ValueError("file too large for this simple writer")

    header = (b"\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" + bytes(16) + struct.pack("<HHHHH", 0x3E, 3, 0xFFFE, 9, 6)
              + bytes(6) + struct.pack("<IIIIIIIII", 0, n_fat, dir_start, 0, CUTOFF, minifat_start,
                                        len(minifat) and -(-len(minifat) * 4 // SECTOR), END, 0))
    difat = [fat_start + i for i in range(n_fat)] + [FREE] * (109 - n_fat)
    header += b"".join(struct.pack("<I", x) for x in difat)
    return header + b"".join(sectors)


# ---------------------------------------------------------------- images (1x1 px)
def images():
    img = Image.new("RGB", (1, 1), (221, 221, 221))
    for ext, fmt, kw in [
        ("jpg", "JPEG", {"quality": 10}), ("jpeg", "JPEG", {"quality": 10}), ("png", "PNG", {"optimize": True}),
        ("gif", "GIF", {}), ("bmp", "BMP", {}), ("ico", "ICO", {"sizes": [(1, 1)]}), ("webp", "WEBP", {"quality": 10}),
        ("tif", "TIFF", {}), ("tiff", "TIFF", {}), ("pcx", "PCX", {}), ("avif", "AVIF", {"quality": 10}),
    ]:
        buf = io.BytesIO()
        (img.convert("P") if fmt == "GIF" else img).save(buf, fmt, **kw)
        write(ext, buf.getvalue())


# ---------------------------------------------------------------- audio / video (shortest, tiniest)
def ffmpeg(ext, args, fmt=None):
    with tempfile.TemporaryDirectory() as tmp:
        out = os.path.join(tmp, "out." + ext)
        cmd = ["ffmpeg", "-hide_banner", "-loglevel", "error", "-y"] + args \
              + ["-map_metadata", "-1", "-fflags", "+bitexact", "-flags:v", "+bitexact", "-flags:a", "+bitexact"]
        if fmt:
            cmd += ["-f", fmt]
        subprocess.run(cmd + [out], check=True)
        with open(out, "rb") as fh:
            write(ext, fh.read())


def media():
    silence = ["-f", "lavfi", "-i", "anullsrc=r=8000:cl=mono", "-t", "0.05"]
    silence22 = ["-f", "lavfi", "-i", "anullsrc=r=22050:cl=mono", "-t", "0.05"]
    frame = ["-f", "lavfi", "-i", "color=c=gray:s=16x16:r=1", "-frames:v", "1"]
    ffmpeg("mp3", silence + ["-c:a", "libmp3lame", "-b:a", "8k"])
    ffmpeg("mpa", ["-f", "lavfi", "-i", "anullsrc=r=32000:cl=mono", "-t", "0.05", "-c:a", "mp2", "-b:a", "32k"], "mp2")
    ffmpeg("wav", silence + ["-c:a", "pcm_u8"])
    ffmpeg("au", silence + ["-c:a", "pcm_mulaw"])
    ffmpeg("ogg", silence + ["-c:a", "libopus", "-b:a", "6k"])
    ffmpeg("m4a", silence + ["-c:a", "aac", "-b:a", "8k"])
    ffmpeg("wma", silence22 + ["-c:a", "wmav2", "-b:a", "24k"], "asf")
    ffmpeg("asf", silence22 + ["-c:a", "wmav2", "-b:a", "24k"], "asf")
    ffmpeg("ra", silence + ["-c:a", "real_144"], "rm")
    ffmpeg("rm", silence + ["-c:a", "real_144"], "rm")
    x264 = ["-c:v", "libx264", "-preset", "ultrafast", "-pix_fmt", "yuv420p"]
    ffmpeg("mp4", frame + x264)
    ffmpeg("m4v", frame + x264, "mp4")
    ffmpeg("mov", frame + x264)
    ffmpeg("mkv", frame + x264)
    ffmpeg("avi", frame + ["-c:v", "mpeg4"])
    ffmpeg("webm", frame + ["-c:v", "libvpx", "-b:v", "1k"])
    ffmpeg("ogv", ["-f", "lavfi", "-i", "color=c=gray:s=32x32:r=1", "-frames:v", "1", "-c:v", "libtheora"])
    ffmpeg("flv", frame + ["-c:v", "flv"])
    ffmpeg("wmv", frame + ["-c:v", "wmv2"], "asf")
    ffmpeg("mpg", frame + ["-c:v", "mpeg1video", "-r", "24"], "mpeg")
    ffmpeg("mpeg", frame + ["-c:v", "mpeg1video", "-r", "24"], "mpeg")
    # MIDI: header + one empty track (end-of-track event)
    midi = b"MThd" + struct.pack(">IHHH", 6, 0, 1, 96) + b"MTrk" + struct.pack(">I", 4) + b"\x00\xff\x2f\x00"
    write("mid", midi)
    write("midi", midi)


# ---------------------------------------------------------------- archives
def archives():
    inner = [("placeholder.txt", TEXT + "\n")]
    z = zip_bytes(inner)
    for ext in ["zip", "zipx", "jar"]:
        write(ext, z)
    write("gz", gzip.compress((TEXT + "\n").encode(), mtime=0))
    write("bz2", bz2.compress((TEXT + "\n").encode()))
    write("bz", bz2.compress((TEXT + "\n").encode()))
    tar = io.BytesIO()
    with tarfile.open(fileobj=tar, mode="w", format=tarfile.USTAR_FORMAT) as tf:
        data = (TEXT + "\n").encode()
        info = tarfile.TarInfo("placeholder.txt")
        info.size = len(data)
        tf.addfile(info, io.BytesIO(data))
    # header + data block + two end-of-archive blocks; drop tarfile's padding to a 10 KB record
    tar_bytes = tar.getvalue()[:2048]
    write("tar", tar_bytes)
    write("tgz", gzip.compress(tar_bytes, mtime=0))
    # Apple Pages documents are zip packages
    write("pages", z)


def main():
    for tool in ["ffmpeg", "soffice"]:
        if not shutil.which(tool):
            sys.exit("Missing %s" % tool)
    if os.path.isdir(OUT):
        shutil.rmtree(OUT)
    os.makedirs(OUT)
    text_formats()
    pdf()
    docx("docx", "application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml")
    docx("dotx", "application/vnd.openxmlformats-officedocument.wordprocessingml.template.main+xml")
    xlsx("xlsx", "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml")
    xlsx("xltx", "application/vnd.openxmlformats-officedocument.spreadsheetml.template.main+xml")
    office_legacy()
    images()
    media()
    archives()
    # Proprietary / legacy formats with no free encoder (ace, arc, arj, cab, cda, dmg, hqx, sit,
    # sitx, psd, ...) fall back to the extension-less text placeholder at runtime.
    total = 0
    for name in sorted(os.listdir(OUT)):
        size = os.path.getsize(os.path.join(OUT, name))
        total += size
        print("%-24s %7d bytes" % (name, size))
    print("%d files, %d bytes" % (len(os.listdir(OUT)), total))


if __name__ == "__main__":
    main()
