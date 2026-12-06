import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/features/subscription/domain/storage_addon.dart';
import 'package:mobile/features/subscription/domain/subscription_storage.dart';

const _gb = 1024 * 1024 * 1024;

SubscriptionStorage _storage({
  required int usedBytes,
  required int? limitGb,
  List<StorageAddon> addons = const [],
}) => SubscriptionStorage(
  storageUsageBytes: usedBytes,
  storageUsageGb: usedBytes / _gb,
  storageLimitGb: limitGb,
  purchasedAddons: addons,
  remainingStorageGb: limitGb == null ? null : limitGb - usedBytes / _gb,
);

void main() {
  group('SubscriptionStorage.isLimitReached', () {
    test('is false while any space remains', () {
      expect(
        _storage(usedBytes: 10 * _gb - 1, limitGb: 10).isLimitReached,
        isFalse,
      );
      expect(_storage(usedBytes: 0, limitGb: 10).isLimitReached, isFalse);
    });

    test(
      'is true at exactly 100% — the same >= test the backend gate uses',
      () {
        expect(
          _storage(usedBytes: 10 * _gb, limitGb: 10).isLimitReached,
          isTrue,
        );
      },
    );

    test('is true when over the allowance', () {
      expect(_storage(usedBytes: 12 * _gb, limitGb: 10).isLimitReached, isTrue);
    });

    test(
      'follows the effective allowance (base + active add-ons), not the base',
      () {
        // 10 GB used: full on a 10 GB allowance, not full once a 10 GB add-on
        // makes the backend report 20 GB.
        expect(
          _storage(usedBytes: 10 * _gb, limitGb: 10).isLimitReached,
          isTrue,
        );
        expect(
          _storage(usedBytes: 10 * _gb, limitGb: 20).isLimitReached,
          isFalse,
        );
      },
    );

    test(
      'is false when the backend reports no resolvable plan (null limit)',
      () {
        expect(
          _storage(usedBytes: 50 * _gb, limitGb: null).isLimitReached,
          isFalse,
        );
      },
    );
  });

  group('SubscriptionStorage.usedPercentage', () {
    test('is usage over the allowance in percent', () {
      expect(_storage(usedBytes: 5 * _gb, limitGb: 10).usedPercentage, 50);
      expect(_storage(usedBytes: 10 * _gb, limitGb: 10).usedPercentage, 100);
      expect(_storage(usedBytes: 0, limitGb: 10).usedPercentage, 0);
    });

    test('is not capped, so an over-allowance business reads above 100', () {
      expect(_storage(usedBytes: 12 * _gb, limitGb: 10).usedPercentage, 120);
    });

    test('is null when there is no allowance to compare with', () {
      expect(
        _storage(usedBytes: 5 * _gb, limitGb: null).usedPercentage,
        isNull,
      );
      expect(_storage(usedBytes: 5 * _gb, limitGb: 0).usedPercentage, isNull);
    });
  });

  test('allowanceBytes converts the GB limit using 1024^3', () {
    expect(_storage(usedBytes: 0, limitGb: 25).allowanceBytes, 25 * _gb);
    expect(_storage(usedBytes: 0, limitGb: null).allowanceBytes, isNull);
  });
}
