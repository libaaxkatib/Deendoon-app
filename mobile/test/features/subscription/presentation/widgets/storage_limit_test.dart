import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:mobile/core/localization/somali_fallback_delegates.dart';
import 'package:mobile/core/network/api_exception.dart';
import 'package:mobile/features/subscription/data/subscription_repository.dart';
import 'package:mobile/features/subscription/domain/storage_addon.dart';
import 'package:mobile/features/subscription/domain/subscription.dart';
import 'package:mobile/features/subscription/domain/subscription_plan.dart';
import 'package:mobile/features/subscription/domain/subscription_storage.dart';
import 'package:mobile/features/subscription/presentation/providers/storage_limit_providers.dart';
import 'package:mobile/features/subscription/presentation/providers/subscription_providers.dart';
import 'package:mobile/features/subscription/presentation/screens/storage_screen.dart';
import 'package:mobile/features/subscription/presentation/widgets/storage_limit_banner.dart';
import 'package:mobile/features/subscription/presentation/widgets/storage_limit_feedback.dart';
import 'package:mobile/l10n/generated/app_localizations.dart';
import 'package:mocktail/mocktail.dart';

class _MockSubscriptionRepository extends Mock
    implements SubscriptionRepository {}

const _gb = 1024 * 1024 * 1024;

const _title = 'Storage Limit Reached!';
const _message =
    'You have reached your storage limit. You cannot upload additional documents until you free up space or upgrade your storage.';
const _upgrade = 'Upgrade Storage';

const _freePlan = SubscriptionPlan(
  id: 'plan-free',
  name: 'Free',
  monthlyPrice: '0.00',
  customerLimit: 2,
  storageLimit: 10,
  analyticsEnabled: false,
  trialEligible: false,
  features: [],
);

final _subscription = Subscription(
  plan: _freePlan,
  planName: 'Free',
  planPrice: '0.00',
  onTrial: false,
  trialEndsAt: null,
  startedAt: DateTime.utc(2026, 1, 1),
  expiresAt: null,
  subscriptionStatus: 'active',
  customerUsage: 1,
  customerLimit: 2,
  storageUsageBytes: 0,
  storageLimit: 10,
  analyticsEnabled: false,
  readOnly: false,
);

StorageAddon _activeAddon(int gb) => StorageAddon(
  id: 'addon-$gb',
  tenantId: 'tenant-1',
  tenantName: null,
  storagePackage: '${gb}gb',
  storageSize: gb,
  monthlyPrice: '2.00',
  paymentReference: 'PAY-$gb',
  status: 'active',
  startedAt: DateTime.utc(2026, 7, 1),
  expiresAt: DateTime.utc(2026, 8, 1),
  approvedBy: 'user-2',
  approvedAt: DateTime.utc(2026, 7, 1),
  rejectionReason: null,
  rejectionReasons: null,
);

SubscriptionStorage _storage({
  required double usedGb,
  required int limitGb,
  List<StorageAddon> addons = const [],
}) => SubscriptionStorage(
  storageUsageBytes: (usedGb * _gb).round(),
  storageUsageGb: usedGb,
  storageLimitGb: limitGb,
  purchasedAddons: addons,
  remainingStorageGb: limitGb - usedGb,
);

const _delegates = [
  AppLocalizations.delegate,
  GlobalMaterialLocalizations.delegate,
  GlobalWidgetsLocalizations.delegate,
  GlobalCupertinoLocalizations.delegate,
  SomaliMaterialLocalizationsDelegate(),
  SomaliCupertinoLocalizationsDelegate(),
];

/// A real router with the app's real Storage route, so "Upgrade Storage" is
/// exercised end to end (`context.push('/account/storage')`).
Future<ProviderContainer> _pumpRouterApp(
  WidgetTester tester, {
  required _MockSubscriptionRepository repository,
  required Widget home,
}) async {
  tester.view.physicalSize = const Size(400, 2800);
  tester.view.devicePixelRatio = 1.0;
  addTearDown(tester.view.resetPhysicalSize);
  addTearDown(tester.view.resetDevicePixelRatio);

  when(
    () => repository.fetchSubscription(),
  ).thenAnswer((_) async => _subscription);

  final router = GoRouter(
    routes: [
      GoRoute(
        path: '/',
        builder: (_, _) => Scaffold(body: home),
      ),
      GoRoute(
        path: '/account/storage',
        builder: (_, _) => const StorageScreen(),
      ),
    ],
  );

  await tester.pumpWidget(
    ProviderScope(
      overrides: [subscriptionRepositoryProvider.overrideWithValue(repository)],
      child: MaterialApp.router(
        routerConfig: router,
        locale: const Locale('en'),
        supportedLocales: AppLocalizations.supportedLocales,
        localizationsDelegates: _delegates,
      ),
    ),
  );
  await tester.pumpAndSettle();
  return ProviderScope.containerOf(tester.element(find.byType(Scaffold).first));
}

Future<void> _openStorageScreen(WidgetTester tester) async {
  final context = tester.element(find.byType(Scaffold).first);
  GoRouter.of(context).push('/account/storage');
  await tester.pumpAndSettle();
}

void main() {
  late _MockSubscriptionRepository repository;

  setUp(() => repository = _MockSubscriptionRepository());

  group('StorageLimitBanner', () {
    testWidgets(
      'appears with the title, message and Upgrade Storage when usage '
      'reaches 100%',
      (tester) async {
        when(
          () => repository.fetchStorage(),
        ).thenAnswer((_) async => _storage(usedGb: 10, limitGb: 10));

        await _pumpRouterApp(
          tester,
          repository: repository,
          home: const StorageLimitBanner(),
        );

        expect(find.text(_title), findsOneWidget);
        expect(find.text(_message), findsOneWidget);
        expect(find.widgetWithText(OutlinedButton, _upgrade), findsOneWidget);
      },
    );

    testWidgets('stays hidden while any space remains', (tester) async {
      when(
        () => repository.fetchStorage(),
      ).thenAnswer((_) async => _storage(usedGb: 9.99, limitGb: 10));

      await _pumpRouterApp(
        tester,
        repository: repository,
        home: const StorageLimitBanner(),
      );

      expect(find.text(_title), findsNothing);
      expect(find.text(_upgrade), findsNothing);
    });

    testWidgets(
      'follows the effective allowance: an active add-on that lifts the limit '
      'clears it',
      (tester) async {
        // 10 GB used, base 10 + a 10 GB active add-on = 20 GB allowance.
        when(() => repository.fetchStorage()).thenAnswer(
          (_) async =>
              _storage(usedGb: 10, limitGb: 20, addons: [_activeAddon(10)]),
        );

        await _pumpRouterApp(
          tester,
          repository: repository,
          home: const StorageLimitBanner(),
        );

        expect(find.text(_title), findsNothing);
      },
    );

    testWidgets(
      'stays hidden (silently) when the storage figures fail to load',
      (tester) async {
        when(
          () => repository.fetchStorage(),
        ).thenThrow(Exception('network down'));

        await _pumpRouterApp(
          tester,
          repository: repository,
          home: const StorageLimitBanner(),
        );

        expect(find.text(_title), findsNothing);
        expect(find.text('Retry'), findsNothing);
      },
    );

    testWidgets(
      'Upgrade Storage opens the existing Storage screen with the four '
      'add-on packages',
      (tester) async {
        when(
          () => repository.fetchStorage(),
        ).thenAnswer((_) async => _storage(usedGb: 10, limitGb: 10));

        await _pumpRouterApp(
          tester,
          repository: repository,
          home: const StorageLimitBanner(),
        );

        await tester.tap(find.widgetWithText(OutlinedButton, _upgrade));
        await tester.pumpAndSettle();

        expect(find.byType(StorageScreen), findsOneWidget);
        expect(find.text('Available Storage Packages'), findsOneWidget);
        for (final label in ['10GB', '25GB', '50GB', '100GB']) {
          expect(find.text(label), findsOneWidget);
        }
      },
    );

    testWidgets(
      'can be dismissed for the session, and re-arms once usage is back '
      'under the allowance',
      (tester) async {
        var full = true;
        when(() => repository.fetchStorage()).thenAnswer(
          (_) async => full
              ? _storage(usedGb: 10, limitGb: 10)
              : _storage(usedGb: 3, limitGb: 10),
        );

        final container = await _pumpRouterApp(
          tester,
          repository: repository,
          home: const StorageLimitBanner(),
        );
        expect(find.text(_title), findsOneWidget);

        await tester.tap(find.byTooltip('Dismiss'));
        await tester.pumpAndSettle();
        expect(find.text(_title), findsNothing);
        expect(container.read(storageLimitBannerDismissedProvider), isTrue);

        // Re-fetching while still full does not bring it back (no nagging)...
        container.invalidate(subscriptionStorageProvider);
        await tester.pumpAndSettle();
        expect(find.text(_title), findsNothing);

        // ...but once the business is back under its limit the flag re-arms...
        full = false;
        container.invalidate(subscriptionStorageProvider);
        await tester.pumpAndSettle();
        expect(container.read(storageLimitBannerDismissedProvider), isFalse);

        // ...so a later full quota shows the banner again.
        full = true;
        container.invalidate(subscriptionStorageProvider);
        await tester.pumpAndSettle();
        expect(find.text(_title), findsOneWidget);
      },
    );

    testWidgets(
      'the variant without an action or dismissal shows only the message',
      (tester) async {
        when(
          () => repository.fetchStorage(),
        ).thenAnswer((_) async => _storage(usedGb: 10, limitGb: 10));

        await _pumpRouterApp(
          tester,
          repository: repository,
          home: const StorageLimitBanner(
            showUpgradeAction: false,
            dismissible: false,
          ),
        );

        expect(find.text(_title), findsOneWidget);
        expect(find.text(_upgrade), findsNothing);
        expect(find.byTooltip('Dismiss'), findsNothing);
      },
    );
  });

  group('showStorageLimitFeedback', () {
    const storageError = ApiException(
      message:
          'Storage limit reached. Please free up space or purchase additional storage before uploading.',
      statusCode: 422,
      fieldErrors: {
        'storage': ['Storage limit reached.'],
      },
    );

    Future<bool?> pumpButton(WidgetTester tester, Object error) async {
      when(
        () => repository.fetchStorage(),
      ).thenAnswer((_) async => _storage(usedGb: 3, limitGb: 10));
      bool? handled;
      await _pumpRouterApp(
        tester,
        repository: repository,
        home: Consumer(
          builder: (context, ref, _) => ElevatedButton(
            onPressed: () =>
                handled = showStorageLimitFeedback(context, ref, error),
            child: const Text('Upload'),
          ),
        ),
      );
      await tester.tap(find.text('Upload'));
      await tester.pump();
      return handled;
    }

    testWidgets(
      'turns a storage-limit refusal into a clear message with an Upgrade '
      'Storage action that opens the Storage screen',
      (tester) async {
        final handled = await pumpButton(tester, storageError);
        // Let the snackbar finish sliding in (it stays up for 8 seconds).
        await tester.pump(const Duration(milliseconds: 750));

        expect(handled, isTrue);
        expect(find.text(_message), findsOneWidget);
        expect(find.widgetWithText(SnackBarAction, _upgrade), findsOneWidget);

        await tester.tap(find.widgetWithText(SnackBarAction, _upgrade));
        await tester.pumpAndSettle();
        expect(find.byType(StorageScreen), findsOneWidget);
      },
    );

    testWidgets('leaves every other error to the caller', (tester) async {
      final handled = await pumpButton(
        tester,
        const ApiException(message: 'Customer not found', statusCode: 404),
      );

      expect(handled, isFalse);
      expect(find.byType(SnackBar), findsNothing);
    });

    testWidgets('ignores non-API errors', (tester) async {
      final handled = await pumpButton(tester, Exception('boom'));

      expect(handled, isFalse);
      expect(find.byType(SnackBar), findsNothing);
    });
  });

  group('Storage screen', () {
    testWidgets(
      'shows total allowance, used, remaining, usage percentage and active '
      'add-ons',
      (tester) async {
        when(() => repository.fetchStorage()).thenAnswer(
          (_) async =>
              _storage(usedGb: 5, limitGb: 20, addons: [_activeAddon(10)]),
        );

        await _pumpRouterApp(
          tester,
          repository: repository,
          home: const SizedBox.shrink(),
        );
        await _openStorageScreen(tester);

        expect(find.text('Effective Storage Allowance'), findsOneWidget);
        expect(find.text('20 GB'), findsOneWidget);
        expect(find.text('Storage Used'), findsOneWidget);
        expect(find.text('Remaining Storage'), findsOneWidget);
        expect(find.text('15.00 GB'), findsOneWidget);
        expect(find.text('Usage'), findsOneWidget);
        expect(find.text('25.0%'), findsOneWidget);
        expect(find.text('Active Storage Add-ons'), findsOneWidget);
        // Not full: no limit banner.
        expect(find.text(_title), findsNothing);
      },
    );

    testWidgets(
      'at 100% it shows the limit message (no duplicate Upgrade button) '
      'above the packages that can be requested',
      (tester) async {
        when(
          () => repository.fetchStorage(),
        ).thenAnswer((_) async => _storage(usedGb: 10, limitGb: 10));

        await _pumpRouterApp(
          tester,
          repository: repository,
          home: const SizedBox.shrink(),
        );
        await _openStorageScreen(tester);

        expect(find.text(_title), findsOneWidget);
        expect(find.text('100.0%'), findsOneWidget);
        expect(find.text(_upgrade), findsNothing);
        for (final label in ['10GB', '25GB', '50GB', '100GB']) {
          expect(find.text(label), findsOneWidget);
        }
      },
    );
  });
}
