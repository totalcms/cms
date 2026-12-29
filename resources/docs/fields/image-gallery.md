---
title: "Image & Gallery"
description: "Configure image and gallery upload fields in Total CMS with validation rules, location stripping, and image or text watermark settings."
---

# Image & Gallery

## Photo Credit

Every image, and every image in a gallery, can carry a credit: who made it and where it came from. Open the image's edit dialog and fill in the **Credit** section. All of it is optional.

| Key | What it holds |
|---|---|
| `author` | The photographer or artist |
| `authorUrl` | A link to them (http or https) |
| `source` | Where the image came from, such as Pixabay |
| `sourceUrl` | The image's page at the source |
| `license` | The license it is used under |

It is stored on the image as a `credit` object, only when at least one key has a value. Links that are not http or https are dropped. Nothing prints it by default; a template shows it where the design wants one:

```twig
{% set credit = item.image.credit ?? {} %}
{% if credit.author is defined %}
  <small>
    Photo:
    {% if credit.authorUrl is defined %}<a href="{{ credit.authorUrl }}">{{ credit.author }}</a>{% else %}{{ credit.author }}{% endif %}
    {% if credit.source is defined %} on {{ credit.source }}{% endif %}
  </small>
{% endif %}
```

Agents set it over MCP with `attach_file_from_url` or `patch_object`, and `tcms starter:export` lists every credited image in the starter's `CREDITS.md`.

## Adding photos from another source

Image and gallery fields accept photos from other parts of the admin page, not only files from your computer. The [Stock Photos](docs/extensions/stock-photos) extension uses this, and an extension of your own can too: a panel for a client's photo library, say.

A photo source hands the field a list of photos:

```json
{
  "photos": [
    {
      "url": "/admin/ext/acme/library/file?id=42",
      "filename": "terrace-at-dusk",
      "alt": "The terrace at dusk",
      "credit": { "author": "Ana Ruiz", "source": "Acme Library" },
      "tags": ["terrace", "evening"],
      "focalpoint": { "x": 40, "y": 60 }
    }
  ]
}
```

Only `url` is required. It must be one the admin page can fetch: on the same site, or on a server that allows cross-origin requests (CORS). The field downloads each photo, then uploads it like a dropped file, so the field's upload rules apply. `alt`, `credit`, `tags`, `link` and `focalpoint` are saved on the stored image; anything else in a photo is ignored.

There are two ways to hand over the list:

- **Drag:** on `dragstart`, put the JSON in the drag data as `application/x-totalcms-photo`.

  ```js
  img.addEventListener("dragstart", event => {
    event.dataTransfer.setData("application/x-totalcms-photo", JSON.stringify(payload));
  });
  ```

- **Insert:** call the field's `insertPhotos()`. Each image and gallery field's container (`.form-field.image-field`, `.form-field.gallery-field`) has its field object on `totalfield`.

  ```js
  document.querySelector(".gallery-field").totalfield.insertPhotos(payload);
  ```

An image field takes the first photo; a gallery takes them all, in order. `insertPhotos()` returns a promise of how many photos were added. A photo that fails to download is skipped.

## Upload Validation

The following JSON is sample settings that you can use for image and file validation rules
for uploads. You do you need to supply all rules. You can pick and choose which rules you
want to use.

```json
{
	"rules" : {
		"size"        : {"min":0,"max":300},
		"height"      : {"min":500,"max":1000},
		"width"       : {"min":500,"max":1000},
		"size"        : {"min":0,"max":1000},
		"count"       : {"max":10},
		"orientation" : "landscape",
		"aspectratio" : "4:3",
		"filetype"    : ["image/jpeg", "image/png"],
		"filename"    : ["image.jpg"],
	}
}
```

## Parallel Uploads

When you add several images to a gallery, Total CMS uploads 3 of them at the same time. The `parallelUploads` setting changes that number. Set it to `1` to upload one image at a time.

```json
{
	"parallelUploads": 1
}
```

- **parallelUploads** — How many files the field uploads at the same time. A whole number, 1 or more. Default: `3`.

A lower number puts less load on the server, which helps on a small hosting plan or with very large images. A higher number can finish a large batch sooner on a fast connection. The setting does not limit how many images the gallery can hold; use the `count` rule for that.

Depot and depot drop fields take the same setting. Image and file fields hold one file, so the setting changes nothing there.

## Skip EXIF and Palette Extraction

By default, every image upload extracts EXIF metadata and generates a color palette. For large gallery uploads (50+ images), this can significantly slow down the upload process. This works on both image and gallery fields. You can disable either or both per-field using these settings:

- **extractExif** — When `false`, skips EXIF/IPTC/XMP metadata extraction. Default: `true`.
- **extractPalette** — When `false`, skips color palette generation. Default: `true`.

```json
{
    "extractExif": false,
    "extractPalette": false
}
```

### Important Notes

- **Defaults to enabled** — Omitting these settings preserves current behavior (both extraction types run).
- **Applies to new uploads only** — Existing images retain their saved metadata.
- **EXIF alt/tags** — When `extractExif` is `false`, EXIF-based auto-population of alt text and tags is also skipped.

## Privacy: Gather Image Location Data

The `gatherLocation` setting controls whether GPS and location metadata is extracted from uploaded images. When enabled (default), location fields are included in the extracted EXIF data. When disabled, location fields are stripped after extraction, while preserving all other metadata (camera, lens, exposure, author, copyright, date).

This is a **global configuration setting** in `tcms.php` (not a per-field setting). It applies to all image and gallery uploads site-wide.

### Configuration

To disable location data gathering, add to your `tcms.php` file:

```php
return [
	'imageworks' => [
		'gatherLocation' => false,
	],
];
```

### Location Fields

The following EXIF fields are controlled by this setting:

| Field | Source |
|-------|--------|
| `latitude` | EXIF GPS IFD |
| `longitude` | EXIF GPS IFD |
| `altitude` | EXIF GPS IFD |
| `country` | XMP / IPTC |
| `state` | XMP / IPTC |
| `city` | XMP / IPTC |
| `sublocation` | XMP / IPTC |

### When to Disable

- **GDPR compliance** — Avoid storing GPS coordinates from user-uploaded images
- **Privacy protection** — Prevent accidental exposure of location data on public sites
- **Photography sites** — When location data should not be embedded in published images

### Important Notes

- **Default is `true`** — Location data is gathered by default
- **Non-destructive** — The original uploaded file is not modified; only the extracted metadata stored in JSON is affected
- **Applies to new uploads only** — Existing images already saved retain their metadata

## Watermarks

Watermark settings allow you to automatically apply watermarks to images and gallery images. These settings are enforced at the image generation level and **cannot be bypassed via URL manipulation**, making them ideal for protecting photography and copyrighted content.

### Security Model

Watermark settings are enforced during image processing:
- **Cannot be removed** via URL parameters
- **Cannot be overridden** via URL parameters: they are drawn last, on top of any marks the URL asks for, and no URL parameter (not even `markalpha=0`) changes them
- **Protects all image requests** (Twig templates, direct API access, etc.)
- **Maximum security** for photographers and content creators

### Image Watermarks
```json
{
	"watermark": {
		"mark": "logo.png",
		"markw": "200",
		"markh": "100",
		"markpad": "10",
		"markpos": "bottom-right",
		"markalpha": 80
	}
}
```

- **mark** - Path to watermark image file
- **markw** - Watermark width (pixels or percentage like "50w")
- **markh** - Watermark height (pixels or percentage)
- **markpad** - Padding from edge in pixels
- **markpos** - Position: `top-left`, `top`, `top-right`, `left`, `center`, `right`, `bottom-left`, `bottom`, `bottom-right`, or `tile` to repeat the logo over the whole image
- **markalpha** - Transparency (0-100, where 100 is fully opaque). Tiled logos default to 30
- **markrepeat** - With `tile`, how many logos run across the image (1-12, default 4)

Replacing the watermark image with a new file under the same name re-renders every image on its next request.

#### Tiled Logo Watermark

```json
{
	"watermark": {
		"mark": "logo.png",
		"markpos": "tile",
		"markrepeat": 5,
		"limit": 800
	}
}
```

The logo repeats in offset rows across the whole image. Size, padding and fit settings don't apply to a tiled logo. See [ImageWorks → Tiled Logo Watermarks](docs/twig/imageworks#tiled-logo-watermarks).

### Text Watermarks
```json
{
	"watermark": {
		"marktext": "© 2024 Your Name",
		"marktextfont": "RobotoRegular",
		"marktextsize": 24,
		"marktextcolor": "ffffff",
		"marktextangle": 0,
		"marktextw": "100w",
		"marktextpad": "10",
		"marktextpos": "bottom-right",
		"marktextalpha": 80
	}
}
```

- **marktext** - Text to display as watermark
- **marktextfont** - Font name (TTF/OTF fonts from watermark-fonts depot, or "RobotoRegular" default)
- **marktextsize** - Font size in pixels. Set it without `marktextw` for a fixed size
- **marktextcolor** - Text color in hex (without #)
- **marktextangle** - Rotation angle in degrees
- **marktextw** - Text width (pixels or percentage). With neither this nor `marktextsize`, the text spans 40% of the image width
- **marktextpad** - Padding from edge in pixels
- **marktextpos** - Position (same options as image watermark), or `tile` to repeat the text over the whole image
- **marktextalpha** - Text transparency (0-100). Tiled marks default to 30
- **marktextstroke** / **marktextstrokecolor** - Outline width as a percentage of the font size (0-25), and its color (default `000000`)
- **marktextshadow** / **marktextshadowcolor** - Drop shadow offset as a percentage of the font size (0-25), and its color (default `000000`)
- **marktextrepeat** - With `tile`, how many marks run across the image (1-12, default 4)

#### Tiled Text Watermark

```json
{
	"watermark": {
		"marktext": "© Studio",
		"marktextpos": "tile",
		"marktextstroke": 2,
		"limit": 800
	}
}
```

The text repeats in offset rows across the whole image at 30°, so no corner is left clean to crop out. See [ImageWorks → Text Watermarks](docs/twig/imageworks#text-watermarks) for every option.

### Combined Watermarks
You can use both image and text watermarks together:

```json
{
	"watermark": {
		"mark": "logo.png",
		"markpos": "bottom-left",
		"markalpha": 70,
		"marktext": "© 2024",
		"marktextpos": "bottom-right",
		"marktextsize": 18
	}
}
```

A schema text mark replaces a text mark the URL sends, and a schema logo replaces the URL's logo. Layers a template lists in [`marks`](docs/twig/imageworks#layered-marks) stay, under the schema's watermark.

### Dimension-Based Watermark Control

The `limit` setting allows you to apply watermarks only to images above a certain size. This is perfect for showing clean thumbnails while protecting full-size images.

```json
{
	"watermark": {
		"marktext": "© Photography Studio",
		"marktextpos": "bottom-right",
		"limit": 800
	}
}
```

#### How the Limit Works

Watermarks are applied when:
- **No limit is set** - Always apply watermark
- **No dimensions requested** (original image) - Always apply watermark
- **Requested width > limit** - Apply watermark
- **Requested height > limit** - Apply watermark
- **Both width AND height ≤ limit** - No watermark

The width and height include `dpr`: `?w=600&dpr=3` is an 1800px image, so it is marked.

#### Example Behavior (with limit: 800)

| Image Request | Width | Height | Watermark? |
|--------------|-------|--------|------------|
| `?w=300&h=200` | 300 | 200 | No |
| `?w=300` | 300 | auto | No |
| `?h=600` | auto | 600 | No |
| `?w=1200&h=600` | 1200 | 600 | Yes |
| `?w=600&h=1000` | 600 | 1000 | Yes |
| No parameters | Original | Original | Yes |

### Real-World Examples

#### Photography Portfolio
Small thumbnails without watermarks, full images protected:

```json
{
	"gallery": {
		"$ref": "https://www.totalcms.co/schemas/properties/gallery.json",
		"settings": {
			"watermark": {
				"marktext": "© John Doe Photography",
				"marktextpos": "bottom-right",
				"marktextsize": 20,
				"marktextcolor": "ffffff",
				"marktextalpha": 80,
				"limit": 800
			}
		}
	}
}
```

Usage in templates:
```twig
{# Thumbnail - no watermark #}
{{ cms.render.gallery(id, {w: 300, h: 200}) }}

{# Full size - watermarked #}
{{ cms.render.gallery(id, {w: 1200}, {w: 1920}) }}
```

#### Stock Photography
Centered watermark with transparency for all images:

```json
{
	"image": {
		"$ref": "https://www.totalcms.co/schemas/properties/image.json",
		"settings": {
			"watermark": {
				"mark": "watermark-logo.png",
				"markpos": "center",
				"markalpha": 50,
				"markw": "40w"
			}
		}
	}
}
```

#### E-commerce Product Images
"Sample" watermark on large product images only:

```json
{
	"image": {
		"$ref": "https://www.totalcms.co/schemas/properties/image.json",
		"settings": {
			"watermark": {
				"marktext": "SAMPLE",
				"marktextpos": "center",
				"marktextsize": 72,
				"marktextcolor": "ff0000",
				"marktextalpha": 30,
				"limit": 1000
			}
		}
	}
}
```

### Custom Watermark Fonts

To use custom fonts for text watermarks:

1. Upload TTF or OTF fonts to a depot collection (default: `watermark-fonts`)
2. Reference the font by name (with or without `.ttf` extension):

```json
{
	"watermark": {
		"marktext": "© Photography Studio",
		"marktextfont": "CustomFont",
		"marktextsize": 24
	}
}
```

Or with extension:
```json
{
	"watermark": {
		"marktextfont": "CustomFont.ttf"
	}
}
```

The system will automatically load fonts from the depot. If the font is not found, it falls back to the default RobotoRegular font.

### Watermark Notes

- **Security**: Watermark settings are enforced server-side during image generation. Users cannot bypass watermarks by manipulating URLs.
- **Limit Setting**: The `limit` setting cannot be overridden via URL parameters - it's schema-only for security.
- **Performance**: Small thumbnails below the limit threshold skip watermark processing for better performance.
- **Flexibility**: Watermark settings provide the perfect balance between user experience (clean thumbnails) and content protection (watermarked full-size images).
