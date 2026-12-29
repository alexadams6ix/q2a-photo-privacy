# Photo Privacy for Question2Answer

A phone writes the GPS position into every photo. When somebody adds one to a question, Question2Answer stores the file as it came if
it is small enough, or if it was uploaded as a link, and everybody can read the position out of it. When it has to shrink a photo, the position is
gone, but so is the note about turning, and portrait photos lie on their side.

This plugin does two things to each uploaded JPEG and PNG, before it is stored:

- **It takes the notes out:** GPS position, camera and serial number, time, comments, prompts of AI programs, the small preview, and films that
  phones hide behind a photo. It doesn't compress the picture again, so nothing gets blurry.
- **It turns photos upright** when Question2Answer makes a new, smaller file of them, and does the same for profile pictures.

Three notes stay on purpose: author and copyright (from EXIF), the colour profile, and the
[IPTC note](https://cv.iptc.org/newscodes/digitalsourcetype/) that a picture was made or changed with AI (`trainedAlgorithmicMedia`,
`compositeWithTrainedAlgorithmicMedia`). When Question2Answer shrinks a photo, it drops all notes, these too.

## Install

1. Download [`photo-privacy.zip`](https://github.com/alexadams6ix/q2a-photo-privacy/releases/latest/download/photo-privacy.zip) and unpack it into
   Question2Answer's `qa-plugin` folder.
2. That's all. Under *Admin → Plugins → Photo Privacy* you can switch off either half.

Needs Question2Answer 1.8 and PHP 7.2 or newer. Turning needs PHP's GD extension, which Question2Answer uses anyway.

## What it doesn't do

- Photos that are already on your site stay as they are.
- GIF, WebP, HEIC, PDF and film files pass unchanged. Question2Answer only takes most of them if you allow all file types.
- Author and copyright lines that stand only in IPTC or XMP go with the rest.
- It can't take out what the picture itself shows.
- HDR photos of newer phones carry a second, hidden picture that makes bright parts glow on some screens. It goes with everything else behind the
  photo, so they look like normal photos.

It sends nothing to any other server.

## Tests

`tests/run.py` installs Question2Answer, uploads photos the way its editor does, and compares the stored files with ExifTool and Pillow. It runs
on GitHub with Question2Answer 1.8.0, 1.8.6 and 1.8.8 and PHP 7.2 to 8.5. `tests/fuzz.php` reads about twelve thousand broken files
and a few that are made to eat memory.

MIT licence. Made by the team of [Imagera](https://imagera.ai). The code was written with AI assistance (Claude Code).
