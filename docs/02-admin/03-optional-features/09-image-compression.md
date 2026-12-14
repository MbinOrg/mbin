# Image compression

You can enable compression of images uploaded to mbin by users or downloaded from remote instances, 
for increased compatibility, to save on size and for a better user experience.

To enable image compression set `MBIN_IMAGE_COMPRESSION_QUALITY` in your `.env` file to a value between 0.3 and 0.95.
This setting is used as a starting point to compress the image. It is gradually lowered (in 0.05 steps) until the maximum size is no longer exceeded.

> [!TIP]
> The maximum file size is determined by the `MBIN_MAX_IMAGE_BYTES` setting in your `.env` file

> [!NOTE]
> Enabling this setting can cause a higher memory usage

## Download and decoding limits

`MBIN_MAX_IMAGE_BYTES` limits the stored image after optional compression. Two separate positive integer settings limit earlier processing:

- `MBIN_IMAGE_DOWNLOAD_MAX_BYTES` defaults to 33554432 bytes (32 MiB). Remote downloads exceeding this limit are rejected before compression. The limit covers both transfer bytes and HTTP-decompressed content written to disk. Set it above your stored-image limit if you want to compress larger originals.
- `MBIN_IMAGE_MAX_PIXELS` defaults to 40000000 pixels (40 megapixels). ImageManager checks width times height before corruption detection decodes the image. This is separate from the file size: a small compressed image may require substantial memory.

The pixel default allows a true-colour pixel buffer of roughly 160 MB within the documented 512 MiB PHP memory limit. Decoding, compression and the application require additional memory, so this is not a guarantee against memory exhaustion. Lower the pixel limit for workers with less available memory; raise it only with sufficient headroom.

## Better compatibility

If a remote image remains above `MBIN_MAX_IMAGE_BYTES` after processing, mbin stores a reference
and loads it directly from the other instance. Images rejected by the download or pixel limits never reach compression.
This works most of the time,
but sometimes website settings will block it and thus your users will see an image that cannot be loaded.
This behavior also introduces web requests to other servers, which may unintentionally leak information to the remote instance. 

If instead your server compresses the image and saves it locally this will never happen.

## Saving space

When image compression is enabled you can reduce your maximum image size to, lets say 1MB. 
Without the compression this might not be suitable, because too many images exceed that size,
and you don't want to risk compatibility problems, 
but with it enabled the images will just be compressed, saving space.

## A better user experience

Normally there is a maximum image size your users must adhere to, but if image compression is enabled,
instead of showing your user an error that the image exceeds that size, the upload goes through and the image is compressed.
