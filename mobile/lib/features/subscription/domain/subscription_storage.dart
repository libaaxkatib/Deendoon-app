import 'storage_addon.dart';

/// Mirrors `SubscriptionController::storage()` exactly — the response
/// shape of `GET /subscription/storage`. `storageLimitGb`/`remainingStorageGb`
/// are null only when the tenant has no resolvable plan at all (see
/// `StorageAddonService::totalStorageAllowance()`'s docblock) — never a
/// stand-in for "unlimited" or "zero".
class SubscriptionStorage {
  final int storageUsageBytes;
  final double storageUsageGb;
  final int? storageLimitGb;
  final List<StorageAddon> purchasedAddons;
  final double? remainingStorageGb;

  const SubscriptionStorage({
    required this.storageUsageBytes,
    required this.storageUsageGb,
    required this.storageLimitGb,
    required this.purchasedAddons,
    required this.remainingStorageGb,
  });

  /// The total allowance (base plan + active add-ons) in bytes, or null when
  /// the backend reports no resolvable plan.
  int? get allowanceBytes =>
      storageLimitGb == null ? null : storageLimitGb! * 1024 * 1024 * 1024;

  /// Share of the allowance in use, uncapped (can exceed 100 if a business
  /// is over its allowance), or null when there is no allowance to compare to.
  double? get usedPercentage {
    final allowance = allowanceBytes;
    if (allowance == null || allowance <= 0) return null;
    return storageUsageBytes / allowance * 100;
  }

  /// The same test the backend's upload gate applies
  /// (`DocumentService::assertCanUpload()`: used bytes >= allowance bytes),
  /// so the app never announces a limit the server would not enforce, nor
  /// misses one it would.
  bool get isLimitReached {
    final allowance = allowanceBytes;
    return allowance != null && storageUsageBytes >= allowance;
  }

  factory SubscriptionStorage.fromJson(Map<String, dynamic> json) =>
      SubscriptionStorage(
        storageUsageBytes: json['storage_usage_bytes'] as int,
        storageUsageGb: (json['storage_usage_gb'] as num).toDouble(),
        storageLimitGb: json['storage_limit_gb'] as int?,
        purchasedAddons: (json['purchased_addons'] as List<dynamic>)
            .map((e) => StorageAddon.fromJson(e as Map<String, dynamic>))
            .toList(),
        remainingStorageGb: (json['remaining_storage_gb'] as num?)?.toDouble(),
      );
}
