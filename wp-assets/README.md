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

```
svn co https://plugins.svn.wordpress.org/YOUR-SLUG
# copy the plugin code into trunk/ (NOT this wp-assets folder)
# copy a tagged copy into tags/1.1.0/
# copy these files + screenshots into assets/
svn add --force trunk tags assets
svn ci -m "Release 1.1.0"
```
