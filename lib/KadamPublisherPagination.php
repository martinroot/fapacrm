<?php
declare(strict_types=1);

/** Fail-closed pagination helpers for Kadam /stats/sites. */
final class KadamPublisherPagination
{
  public static function hasMore(array $data, int $collectedRows, int $pageRows, int $perPage): bool
  {
    if ($pageRows <= 0 || $perPage <= 0) return false;
    if (isset($data['totalRows']) && is_numeric($data['totalRows'])) {
      return $collectedRows < max(0, (int)$data['totalRows']);
    }
    if (array_key_exists('isHasNextPage', $data)) return (bool)$data['isHasNextPage'];
    if (array_key_exists('hasNextPage', $data)) return (bool)$data['hasNextPage'];
    return false;
  }

  public static function isComplete(array $data, int $collectedRows, int $lastPageRows, int $perPage): bool
  {
    if (isset($data['totalRows']) && is_numeric($data['totalRows'])) {
      return $collectedRows >= max(0, (int)$data['totalRows']);
    }
    if ($lastPageRows >= $perPage) return false;
    if (array_key_exists('isHasNextPage', $data)) return !(bool)$data['isHasNextPage'];
    if (array_key_exists('hasNextPage', $data)) return !(bool)$data['hasNextPage'];
    return $lastPageRows < $perPage;
  }
}
