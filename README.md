# Alt Text Generator

Almost working Drupal 11 to generate Media alt tags
using the Google Vision API.

You need a Google API key with Google Vision Cloud API
enabled on a paying account.

The key is referenced in MediaAltTextWorker.php, which
should be modified to make key location configurable
before using this tool in production.

This module converts images to Base64 before sending to
Google, and the Vision API is currently returning an error
when it tries to read the image.

It is possible this module is sending the Media object
rather than the image itself.