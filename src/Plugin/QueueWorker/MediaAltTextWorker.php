<?php

namespace Drupal\alt_text_generator\Plugin\QueueWorker;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\RequeueException;
use Google\Cloud\Vision\V1\Feature\Type;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Google\Cloud\Vision\V1\Client\ImageAnnotatorClient;
use Google\Cloud\Vision\V1\AnnotateImageRequest;
use Google\Cloud\Vision\V1\BatchAnnotateImagesRequest;
use Google\Cloud\Vision\V1\Feature;
use Google\Cloud\Vision\V1\Image;


/**
 * Processes media images through Google Cloud Vision to generate alt text.
 *
 * @QueueWorker(
 *   id = "alt_text_generator_media_alt_text",
 *   title = @Translation("Media Alt Text Generator"),
 *   cron = {"time" = 60}
 * )
 */
class MediaAltTextWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected FileUrlGeneratorInterface $fileUrlGenerator,
    protected LoggerChannelFactoryInterface $loggerFactory,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('entity_type.manager'),
      $container->get('file_url_generator'),
      $container->get('logger.factory'),
    );
  }
/**
 * {@inheritdoc}
 */
public function processItem($data) {
  $logger = $this->loggerFactory->get('alt_text_generator');
  $media_id = $data['media_id'] ?? NULL;
  $field_name = $data['field_name'] ?? 'field_media_image';

  if (!$media_id) {
    return;
  }

  /** @var \Drupal\media\MediaInterface $media */
  $media = $this->entityTypeManager->getStorage('media')->load($media_id);

  if (!$media) {
    $logger->warning('Media entity @id no longer exists, skipping.', ['@id' => $media_id]);
    return;
  }

  $image_field = $media->get($field_name);

  if ($image_field->isEmpty()) {
  // if ($image_field->isEmpty() || !empty($image_field->alt)) {
    return;
  }

  $file = $image_field->entity;
  $logger->info('1. Processing media ID @id for alt text generation.', ['@id' => $media_id]);

  if (!$file) {
    return;
  }

  $file_uri = $file->getFileUri();

  try {
    $alt_text = $this->generateAltTextFromVision($file_uri);

    if ($alt_text) {
      $media->get($field_name)->alt = $alt_text;
      $media->save();

      $logger->info('Set alt text for media @id: "@alt"', [
        '@id' => $media_id,
        '@alt' => $alt_text,
      ]);
    }
  }
  catch (\Exception $e) {
    $logger->error('Vision API error for media @id: @message', [
      '@id' => $media_id,
      '@message' => $e->getMessage(),
    ]);
    throw new RequeueException($e->getMessage(), $e->getCode(), $e);
  }
}

protected function generateAltTextFromVision(string $file_uri): ?string {
  // TODO: Move credentials path to config.
  $credentials_path = PATH_TO_GOOGLE_CREDENTIALS_JSON;

  $file_contents = file_get_contents(\Drupal::service('file_system')->realpath($file_uri));

  if ($file_contents === FALSE) {
    $file_contents = file_get_contents($file_uri);
  }

  if ($file_contents === FALSE) {
    throw new \RuntimeException("Could not read file contents from URI: $file_uri");
  }

  $file_size = strlen($file_contents);
  $max_bytes = 7 * 1024 * 1024;

  if ($file_size > $max_bytes) {
    throw new \RuntimeException("File size $file_size bytes exceeds safe limit.");
  }

  $client = new ImageAnnotatorClient([
    'credentials' => $credentials_path,
  ]);

  try {
    // Build the Image object with base64 content.
    $image = new Image();
    $image->setContent(base64_encode($file_contents));

    // Build Feature objects for each detection type.
    $features = [];

    foreach ([Type::LABEL_DETECTION, Type::WEB_DETECTION, Type::OBJECT_LOCALIZATION] as $type) {
      $feature = new Feature();
      $feature->setType($type);
      $features[] = $feature;
    }

    // Build the AnnotateImageRequest.
    $annotate_request = new AnnotateImageRequest();
    $annotate_request->setImage($image);
    $annotate_request->setFeatures($features);

    // Build the BatchAnnotateImagesRequest.
    $batch_request = new BatchAnnotateImagesRequest();
    $batch_request->setRequests([$annotate_request]);

    // Call batchAnnotateImages instead of annotateImage.
    $batch_response = $client->batchAnnotateImages($batch_request);

    // Get the first response from the batch.
    $responses = $batch_response->getResponses();

    if (empty($responses)) {
      return NULL;
    }

    $response = $responses[0];

    // Check for API-level errors in the response.
    if ($response->hasError()) {
      throw new \RuntimeException('Vision API error: ' . $response->getError()->getMessage());
    }

    return $this->buildAltTextFromResponse($response);
  }
  finally {
    $client->close();
  }
}

  /**
   * Builds a human readable alt text string from the Vision API response.
   */
  protected function buildAltTextFromResponse($response): ?string {
    $parts = [];

    // First try web detection best guess labels — most descriptive.
    $web_detection = $response->getWebDetection();
    if ($web_detection) {
      foreach ($web_detection->getBestGuessLabels() as $label) {
        $parts[] = $label->getLabel();
        break; // Just use the top best guess label.
      }
    }

    // Add top label annotations for additional context.
    $labels = [];
    foreach ($response->getLabelAnnotations() as $label) {
      // Only include high confidence labels.
      if ($label->getScore() >= 0.85) {
        $labels[] = $label->getDescription();
      }
      if (count($labels) >= 3) {
        break;
      }
    }

    if ($labels) {
      $parts = array_merge($parts, $labels);
    }

    // Fall back to object localization if no labels found.
    if (empty($parts)) {
      foreach ($response->getLocalizedObjectAnnotations() as $object) {
        if ($object->getScore() >= 0.85) {
          $parts[] = $object->getName();
        }
        if (count($parts) >= 3) {
          break;
        }
      }
    }

    if (empty($parts)) {
      return NULL;
    }

    // Deduplicate and build the final string.
    $parts = array_unique($parts);
    $alt_text = ucfirst(implode(', ', $parts));

    // Truncate to a reasonable alt text length.
    if (strlen($alt_text) > 125) {
      $alt_text = substr($alt_text, 0, 122) . '...';
    }

    return $alt_text;
  }

}
