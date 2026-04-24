<?php

namespace Drupal\alt_text_generator\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Queue\QueueFactory;

/**
 * Service for queuing media images without alt text.
 */
class AltTextService {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected QueueFactory $queueFactory,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Queries all image media entities missing alt text and queues them.
   */
  public function queueImagesWithoutAltText(): void {
    $logger = $this->loggerFactory->get('alt_text_generator');
    $queue = $this->queueFactory->get('alt_text_generator_media_alt_text');

    $media_storage = $this->entityTypeManager->getStorage('media');

    // Load all published image media entities.
    $media_ids = $media_storage->getQuery()
      ->condition('bundle', 'image')
      ->condition('status', 1)
      ->accessCheck(FALSE)
      ->execute();

    if (empty($media_ids)) {
      return;
    }

    $queued = 0;
    $skipped = 0;

    /** @var \Drupal\media\MediaInterface $media */
    foreach ($media_storage->loadMultiple($media_ids) as $media) {
      $field_name = $this->getImageFieldName($media);

      if (!$field_name) {
        continue;
      }

      $image_field = $media->get($field_name);

      if ($image_field->isEmpty()) {
        continue;
      }

      // Skip if alt text is already set.
      if (!empty($image_field->alt) || $image_field->alt !== 'junk text') {
        // $skipped++;
        // continue;
      }

      $logger->info($image_field->alt);

      $queue->createItem([
        'media_id' => $media->id(),
        'field_name' => $field_name,
      ]);

      $queued++;
    }

    $logger->info('Alt text cron: queued @queued images, skipped @skipped with existing alt text.', [
      '@queued' => $queued,
      '@skipped' => $skipped,
    ]);
  }

  /**
   * Returns the image field name for a given media entity.
   */
  protected function getImageFieldName(\Drupal\media\MediaInterface $media): ?string {
    // Common field names used by core and contrib media image bundles.
    $candidate_fields = [
      'field_media_image',
      'field_image',
      'image',
    ];

    foreach ($candidate_fields as $field_name) {
      if ($media->hasField($field_name)) {
        return $field_name;
      }
    }

    // Fall back to inspecting field definitions for image field type.
    foreach ($media->getFieldDefinitions() as $field_name => $definition) {
      if ($definition->getType() === 'image') {
        return $field_name;
      }
    }

    return NULL;
  }

}
