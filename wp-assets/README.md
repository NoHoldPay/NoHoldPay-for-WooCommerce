# WordPress.org marketplace assets

These files are the WordPress.org Plugin Directory assets. They are NOT part of
the plugin and MUST NOT ship inside the plugin zip (`wp-assets/build-zip.sh`
excludes this folder). On WordPress.org they live in the SVN repo under `/assets`,
alongside `/trunk` and `/tags`, and drive the plugin's directory listing page.

To package the plugin for upload:

```bash
./wp-assets/build-zip.sh
```

That writes `noholdpay-non-custodial-crypto-payments.zip` with the correct
top-level slug folder (no restricted "woocommerce" trademark term).

## What is here

| File | WP.org asset | Size |
|---|---|---|
| `icon-128x128.png` | Plugin icon | 128 x 128 |
| `icon-256x256.png` | Plugin icon (retina) | 256 x 256 |
| `banner-772x250.png` | Header banner | 772 x 250 |
| `banner-1544x500.png` | Header banner (retina) | 1544 x 500 |
| `banner.svg` | Source for the banners (edit, then re-rasterize) | 1544 x 500 |

The banner embeds the official `branding/logo-dark.png` as a base64 data URI (real
mark + arrow + Geist wordmark), so it matches the brand exactly rather than
re-drawing the logo. To swap the logo, re-base64 the source PNG into the `<image>`.

Rasterized from the branding with macOS `sips`:

```bash
sips -s format png ../assets/images/noholdpay-mark.svg --out icon-256x256.png
sips -z 256 256 icon-256x256.png
sips -z 128 128 icon-256x256.png --out icon-128x128.png
sips -s format png banner.svg --out banner-1544x500.png
sips -z 250 772 banner-1544x500.png --out banner-772x250.png
```

## Screenshots (still TODO - capture from a real store)

WordPress reads screenshot captions from `readme.txt` (the `== Screenshots ==`
section) and matches them in order to `screenshot-1.png`, `screenshot-2.png`, ...
placed in this `/assets` folder. Capture these on a real store, in order:

1. `screenshot-1.png` - The hosted crypto checkout the buyer is redirected to
   (coin picker, address, QR, countdown).
2. `screenshot-2.png` - NoHoldPay at WooCommerce checkout, with coin groups
   shown as separate payment methods.
3. `screenshot-3.png` - The gateway settings screen (API key, webhook URL,
   status mapping) with the NoHoldPay branding header.
4. `screenshot-4.png` - The coin-group builder with the searchable icon picker.
5. `screenshot-5.png` - An order advanced to paid by a signed webhook (order
   notes showing the payment id / tx).

## Publishing to WordPress.org SVN (after approval)

Check out the repo ROOT, not just `trunk/`, so `trunk` and the tag folders are
in one working copy:

```
svn co https://plugins.svn.wordpress.org/noholdpay-non-custodial-crypto-payments noholdpay-svn
```

### Cutting a release

```
# stage from the built zip, never by copying this working directory
# (a raw copy carries .DS_Store and the build zip into the repo)
./wp-assets/build-zip.sh
# unpack the zip into trunk/, then copy trunk/ into tags/<version>/
# copy the banner + icon files here, plus screenshot-1..5.png, into assets/
svn add --force trunk tags assets
svn ci -m "Release <version>"
```

Screenshots go in the TOP-LEVEL `assets/` directory, lowercase
`screenshot-1.png` through `screenshot-5.png`, matched in order to the
`== Screenshots ==` captions in `readme.txt`. Never in `trunk/assets` or
`tags/<version>/assets`.

### Changing only readme fields (Tested up to, description, changelog prose)

The directory reads ONLY the `Stable tag:` line from `trunk/readme.txt`. Every
displayed field, including `Tested up to`, is read from the readme in the
folder that line points at. Editing `trunk/readme.txt` alone changes nothing
on the plugin page.

So edit BOTH copies, identically, in one commit:

```
# edit trunk/readme.txt AND tags/<stable-tag>/readme.txt
svn stat                                        # expect exactly those two files
diff trunk/readme.txt tags/<stable-tag>/readme.txt   # expect no output
svn ci -m "Update Tested up to for WordPress X.Y"
```

No version bump and no new tag folder is needed for a readme-only change, and
`Stable tag:` itself must not move. Anything that edits a PHP or JS file is a
code change and does need a new version and a new tag folder. One commit per
change: each push rebuilds every zip.

Allow up to a few hours for the directory to re-parse. Verify with:

```
curl -s "https://api.wordpress.org/plugins/info/1.0/noholdpay-non-custodial-crypto-payments.json" \
  | python3 -c "import sys,json; d=json.load(sys.stdin); print(d['version'], d['tested'])"
```

Note that the `tested` value comes back as the current patch release of the
branch you declared (declaring `7.1` reports as `7.1.x`). Write the major only.
A patch-level value in `readme.txt` is itself a Plugin Check error.
