"""Installs a real Question2Answer over HTTP and uploads photos the way its editor does.

    python3 tests/run.py <Question2Answer folder with the plugin in qa-plugin>

Needs php, exiftool, Pillow and an empty MySQL database (QA_DB_HOST, QA_DB_USER, QA_DB_PASS, QA_DB_NAME).
"""
import hashlib, http.cookiejar, io, json, os, pathlib, re, secrets, subprocess, sys, tempfile, time, urllib.parse, urllib.request
from PIL import Image, ImageChops, ImageDraw, ImageOps, ImageStat

Q2A, HERE = pathlib.Path(sys.argv[1]).resolve(), pathlib.Path(__file__).resolve().parent
SITE = "http://127.0.0.1:8421/index.php"
WORK = pathlib.Path(tempfile.mkdtemp())
AI = "http://cv.iptc.org/newscodes/digitalsourcetype/"
failed = []


def check(name, ok, more=""):
    print("ok  " if ok else "FAIL", name, "" if ok else more, flush=True)
    if not ok:
        failed.append(name)


browser = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))


def ask(request, fields=None, files=None, raw=False):
    body, kind = None, None
    if files:
        edge = secrets.token_hex(8)
        body = b"".join(f'--{edge}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode() for k, v in (fields or {}).items())
        for key, (name, data) in files.items():
            body += f'--{edge}\r\nContent-Disposition: form-data; name="{key}"; filename="{name}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode() + data + b"\r\n"
        body, kind = body + f"--{edge}--\r\n".encode(), f"multipart/form-data; boundary={edge}"
    elif fields:
        body, kind = urllib.parse.urlencode(fields).encode(), "application/x-www-form-urlencoded"
    query = urllib.request.Request(f"{SITE}?qa={request}", body, {"Content-Type": kind} if kind else {})
    with browser.open(query, timeout=60) as answer:
        data = answer.read()
    return data if raw else data.decode("utf-8", "replace")


def php(code):
    run = subprocess.run(["php", "-d", "display_errors=1", "-r", f"require 'qa-include/qa-base.php'; {code}"], cwd=Q2A, capture_output=True, text=True)
    if run.returncode or "Warning" in run.stdout or "Fatal" in run.stdout:
        raise SystemExit(run.stdout + run.stderr)
    return run.stdout


def option(**values):
    php("".join(f"qa_opt('{name}', '{value}');" for name, value in values.items()))


def upload(name, data, shrink=True):
    """The stored file, or the editor's message."""
    page = ask("wysiwyg-editor-upload&CKEditorFuncNum=1" + ("&qa_only_image=1" if shrink else ""), files={"upload": (name, data)})
    blob = re.search(r"qa_blobid=(\d+)", page)
    return ask(f"blob&qa_blobid={blob[1]}", raw=True) if blob else page


def notes(data):
    if isinstance(data, str):
        raise SystemExit("Not stored: " + data[:600])
    file = WORK / "look"
    file.write_bytes(data)
    out = subprocess.run(["exiftool", "-j", "-G1", "-a", "-u", "-ee", str(file)], capture_output=True, text=True).stdout
    return {key: value for key, value in json.loads(out)[0].items() if not re.match(r"SourceFile|ExifTool|System|File|Composite|JFIF|ICC|PNG:(Image|Bit|Color|Compr|Filter|Interl)", key)}


def write(data, suffix, *orders):
    """Notes written by exiftool, so that the plugin is not checked against its own idea of EXIF."""
    file = WORK / f"make{suffix}"
    file.write_bytes(data)
    subprocess.run(["exiftool", "-q", "-overwrite_original", *orders, str(file)], check=True)
    return file.read_bytes()


def picture(width=1200, height=900, mode="RGB"):
    image = Image.new(mode, (width, height), (240, 240, 235) if mode == "RGB" else (0, 0, 0, 0))
    draw = ImageDraw.Draw(image)
    draw.rectangle((0, 0, width // 3, height // 4), fill=(200, 30, 30))
    draw.ellipse((width // 2, height // 2, width - 20, height - 20), fill=(30, 60, 200))
    draw.polygon(((20, height - 20), (width // 3, height - 20), (20, height // 2)), fill=(20, 140, 60))
    return image


def save(image, kind, **more):
    out = io.BytesIO()
    image.save(out, kind, **more)
    return out.getvalue()


def differ(one, two):
    one, two = one.convert("RGB"), two.convert("RGB")
    return 999 if one.size != two.size else max(ImageStat.Stat(ImageChops.difference(one, two)).mean)


def opened(data):
    image = Image.open(io.BytesIO(data))
    image.load()
    return image


PRIVATE = ["-GPSLatitude=43.6426", "-GPSLatitudeRef=N", "-GPSLongitude=79.3871", "-GPSLongitudeRef=W", "-Make=Phone", "-Model=Phone 9",
           "-SerialNumber=SN12345", "-DateTimeOriginal=2026:12:29 10:00:00", "-UserComment=at home", "-IPTC:City=Toronto", "-XMP-photoshop:City=Toronto",
           "-XMP-dc:Description=my street", "-Comment=secret"]
KEPT = ["-Artist=Ana Example", "-Copyright=(c) 2026 Ana Example"]


def photo(turn, width=1200, height=900, *more, **options):
    return write(save(picture(width, height), "JPEG", quality=95, **options), ".jpg", *PRIVATE, *KEPT, "-n", f"-Orientation={turn}", *more)


def tests():
    # Without the plugin's work: what Question2Answer does by itself
    option(photo_privacy_clean=0, photo_privacy_turn=0)
    small = photo(6, 400, 300)
    check("switched off, a small photo keeps its GPS position", "GPS:GPSLatitude" in notes(upload("a.jpg", small)))
    check("switched off, a shrunk phone photo lies on its side", opened(upload("a.jpg", photo(6))).size == (600, 450))
    option(photo_privacy_clean=1, photo_privacy_turn=1)

    for turn in range(1, 9):
        data = photo(turn)
        stored = upload("IMG_1.JPG", data)
        upright = ImageOps.exif_transpose(opened(data)).convert("RGB")
        want = upright.resize((600, 600 * upright.height // upright.width), Image.LANCZOS)
        got = opened(stored)
        check(f"orientation {turn}: shrunk to 600 pixels and upright", got.size == want.size and differ(got, want) < 3, f"{got.size} {want.size} {differ(got, want)}")
        check(f"orientation {turn}: no notes in the shrunk file", not {key for key in notes(stored) if not key.startswith("IFD0:Orientation")} or turn == 1 and not re.search("GPS|City|Serial", str(notes(stored))), str(notes(stored)))

    from PIL import ImageCms
    profile = ImageCms.ImageCmsProfile(ImageCms.createProfile("sRGB")).tobytes()
    data = photo(6, 1200, 900, icc_profile=profile, progressive=True) + b"\0\0\0\x18ftypmp42 a film behind the photo, with its own place"
    stored = upload("b.jpg", data, shrink=False)
    left = notes(stored)
    check("the original: only turning, author and copyright are left", set(left) <= {"IFD0:Orientation", "IFD0:Artist", "IFD0:Copyright"} and len(left) == 3, str(left))
    check("the original: author and copyright are right", left.get("IFD0:Artist") == "Ana Example" and left.get("IFD0:Copyright") == "(c) 2026 Ana Example", str(left))
    check("the original: every pixel is the same", opened(data).tobytes() == opened(stored).tobytes())
    check("the original: colour profile stays, the film behind it goes", opened(stored).info.get("icc_profile") == profile and b"ftyp" not in stored)
    check("cleaning twice changes nothing more", upload("b.jpg", stored, shrink=False) == stored)

    stored = upload("c.jpg", small)
    check("a small photo keeps its size and its turning note", opened(stored).size == (400, 300) and notes(stored).get("IFD0:Orientation") and "GPS:GPSLatitude" not in notes(stored))
    stored = upload("c.jpg", photo(6, 800, 500))
    check("a photo that is only too wide while it lies down", opened(stored).size == (500, 800), str(opened(stored).size))

    for word in ("trainedAlgorithmicMedia", "compositeWithTrainedAlgorithmicMedia"):
        stored = upload("d.jpg", photo(1, 400, 300, f"-XMP-iptcExt:DigitalSourceType={AI}{word}"))
        check(f"JPEG: the note {word} stays, the rest goes", notes(stored).get("XMP-iptcExt:DigitalSourceType") == AI + word and "City" not in str(notes(stored)), str(notes(stored)))
    stored = upload("d.jpg", photo(1, 400, 300, f"-XMP-iptcExt:DigitalSourceType={AI}digitalCapture"))
    check("a camera's own source note goes with the rest", "DigitalSourceType" not in str(notes(stored)))

    from PIL.PngImagePlugin import PngInfo
    text = PngInfo()
    text.add_text("parameters", "a portrait of my neighbour")
    text.add_itxt("note", "secret", zip=True)
    image = picture(500, 400, "RGBA")
    data = write(save(image, "PNG", pnginfo=text), ".png", *PRIVATE[:7], "-XMP-dc:Description=my street", f"-XMP-iptcExt:DigitalSourceType={AI}trainedAlgorithmicMedia")
    check("the test PNG really holds a place and a prompt", "GPSLatitude" in str(notes(data)) and "neighbour" in str(notes(data)))
    stored = upload("e.png", data)
    left = notes(stored)
    check("PNG: only the AI note is left", {key for key in left if not key.startswith("XMP-x")} == {"XMP-iptcExt:DigitalSourceType"}, str(left))
    check("PNG: every pixel and the clear background are the same", opened(stored).tobytes() == image.tobytes() and opened(stored).mode == "RGBA")

    option(wysiwyg_editor_upload_all=1)
    for name, data in (("f.gif", save(picture(300, 200), "GIF")), ("g.webp", save(picture(300, 200), "WEBP")), ("h.txt", b"\xff\xd8 no picture"), ("i.jpg", b"no picture")):
        check(f"{name} passes unchanged", upload(name, data, shrink=False) == data)
    cut = photo(1, 400, 300)
    check("a photo that was cut off is cleaned too", b"Toronto" not in upload("j.jpg", cut[:-2000], shrink=False))
    option(wysiwyg_editor_upload_max_size=20000)
    refused = upload("k.jpg", photo(6))
    check("a file over the limit is still refused", isinstance(refused, str) and "size" in refused, str(refused)[:200])
    option(wysiwyg_editor_upload_max_size=8000000)

    option(avatar_allow_upload=1)
    data = photo(6)
    code = re.search(r'name="code"[^>]*value="([^"]+)"', ask("account")) or re.search(r'value="([^"]+)"[^>]*name="code"', ask("account"))
    ask("account", {"handle": "boss", "email": "boss@example.com", "avatar": "uploaded", "dosaveprofile": "1", "code": code[1]}, {"file": ("me.jpg", data)})
    blob = php("echo implode(',', qa_db_read_one_assoc(qa_db_query_sub('SELECT avatarblobid, avatarwidth, avatarheight FROM ^users WHERE handle=$', 'boss')));").split(",")
    check("a profile picture stands upright", blob[1:] == ["300", "400"], str(blob))
    stored = ask(f"blob&qa_blobid={blob[0]}", raw=True)
    check("a profile picture shows the right thing", differ(opened(stored), ImageOps.exif_transpose(opened(data)).convert("RGB").resize((300, 400), Image.LANCZOS)) < 4)

    page = ask("admin/plugins")
    check("the plugin stands on the admin page", "Photo Privacy" in page and "github.com/alexadams6ix/q2a-photo-privacy" in page)
    link = re.search(rf'href="([^"]*show={hashlib.md5(b"photo-privacy").hexdigest()}[^"]*)"', page)
    form = browser.open(urllib.parse.urljoin(SITE, link[1].replace("&amp;", "&").split("#")[0])).read().decode() if link else ""
    boxes = re.findall(r'<input[^>]*photo_privacy_\w+_field[^>]*>', form)
    check("its settings open with both boxes ticked", len(boxes) == 2 and all("checked" in box for box in boxes), str(boxes))


def fuzz():
    file = WORK / "fuzz.jpg"
    file.write_bytes(photo(6, 200, 150, f"-XMP-iptcExt:DigitalSourceType={AI}trainedAlgorithmicMedia"))
    png = WORK / "fuzz.png"
    png.write_bytes(write(save(picture(90, 60, "RGBA"), "PNG"), ".png", *PRIVATE[:7]))
    big = WORK / "big.jpg"
    noise = Image.merge("RGB", [Image.effect_noise((4032, 3024), 40)] * 3)
    big.write_bytes(write(save(noise, "JPEG", quality=92), ".jpg", *PRIVATE))
    run = subprocess.run(["php", "-d", "memory_limit=64M", str(HERE / "fuzz.php"), str(file), str(png), str(big)], capture_output=True, text=True)
    print(run.stdout.strip(), run.stderr.strip()[-600:])
    check("broken files never stop the cleaner", run.returncode == 0)


password = secrets.token_urlsafe(16)
config = (Q2A / "qa-config-example.php").read_text()
for key, name in (("HOSTNAME", "HOST"), ("USERNAME", "USER"), ("PASSWORD", "PASS"), ("DATABASE", "NAME")):
    config = re.sub(rf"(define\('QA_MYSQL_{key}', ')[^']*'", lambda m: m[1] + os.environ[f"QA_DB_{name}"] + "'", config)
(Q2A / "qa-config.php").write_text(config)
log = open(WORK / "server.log", "w")
server = subprocess.Popen(["php", "-d", "display_errors=0", "-d", "log_errors=1", "-d", "error_reporting=-1", "-d", "upload_max_filesize=20M", "-d", "post_max_size=25M", "-S", "127.0.0.1:8421", "-t", str(Q2A)], stdout=log, stderr=log)
try:
    time.sleep(2)
    ask("install", {"create": "Create Database"})
    ask("install", {"super": "Set up the Super Administrator", "handle": "boss", "password": password, "email": "boss@example.com"})
    option(wysiwyg_editor_upload_images=1, wysiwyg_editor_upload_max_size=8000000, max_rate_ip_uploads=1000, max_rate_user_uploads=1000)
    check("signed in as the administrator", "admin/plugins" in ask("admin") or "Administration" in ask("admin"))
    tests()
    fuzz()
    log.flush()
    ours = [line for line in (WORK / "server.log").read_text().splitlines() if re.search(r"qa-plugin/photo-privacy|eval\(\)'d code", line) and re.search("PHP (Warning|Notice|Deprecated|Fatal|Parse)", line)]
    check("PHP has nothing to complain about", not ours, "\n".join(ours[:5]))
finally:
    server.terminate()
    if sys.exc_info()[0]:
        print((WORK / "server.log").read_text()[-3000:])
print(f"{len(failed)} failed")
if failed:
    print((WORK / "server.log").read_text()[-3000:])
sys.exit(bool(failed))
