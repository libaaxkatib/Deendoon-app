import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/core/localization/somali_fallback_delegates.dart';
import 'package:mobile/features/dashboard/data/dashboard_repository.dart';
import 'package:mobile/features/dashboard/domain/business_health.dart';
import 'package:mobile/features/dashboard/domain/dashboard_kpis.dart';
import 'package:mobile/features/dashboard/domain/recent_case.dart';
import 'package:mobile/features/dashboard/domain/todays_overview.dart';
import 'package:mobile/features/dashboard/presentation/screens/home_dashboard_screen.dart';
import 'package:mobile/features/professional_collection/data/professional_collection_repository.dart';
import 'package:mobile/features/professional_collection/domain/professional_collection_summary.dart';
import 'package:mobile/features/subscription/data/subscription_repository.dart';
import 'package:mobile/features/subscription/domain/subscription_storage.dart';
import 'package:mobile/l10n/generated/app_localizations.dart';
import 'package:mocktail/mocktail.dart';

class _MockDashboardRepository extends Mock implements DashboardRepository {}

class _MockProfessionalCollectionRepository extends Mock
    implements ProfessionalCollectionRepository {}

class _MockSubscriptionRepository extends Mock
    implements SubscriptionRepository {}

const _gb = 1024 * 1024 * 1024;

SubscriptionStorage _storage({required int usedGb, required int limitGb}) =>
    SubscriptionStorage(
      storageUsageBytes: usedGb * _gb,
      storageUsageGb: usedGb.toDouble(),
      storageLimitGb: limitGb,
      purchasedAddons: const [],
      remainingStorageGb: (limitGb - usedGb).toDouble(),
    );

const _emptyPcrSummary = ProfessionalCollectionSummary(
  countsByStatus: {
    'submitted': 0,
    'under_review': 0,
    'need_more_information': 0,
    'accepted': 0,
    'assigned': 0,
    'in_progress': 0,
    'recovered': 0,
    'closed': 0,
  },
  totalActive: 0,
  totalRecovered: 0,
  latestRequest: null,
  latestTimelineEvent: null,
);

Future<void> _pump(
  WidgetTester tester, {
  required SubscriptionStorage storage,
}) async {
  tester.view.physicalSize = const Size(400, 2400);
  tester.view.devicePixelRatio = 1.0;
  addTearDown(tester.view.resetPhysicalSize);
  addTearDown(tester.view.resetDevicePixelRatio);

  final dashboard = _MockDashboardRepository();
  when(() => dashboard.fetchBusinessHealth()).thenAnswer(
    (_) async => const BusinessHealth(status: 'neutral_baseline', score: null),
  );
  when(
    () =>
        dashboard.fetchKpis(period: 'this_month', dateFrom: null, dateTo: null),
  ).thenAnswer(
    (_) async => const DashboardKpis(
      totalOutstandingAmount: '800.00',
      totalCollectedPeriod: '100.00',
      highRiskCustomers: 2,
      overdueCount: 2,
      overdueValue: '400.00',
      customersOverCreditLimit: 1,
      activeCollectionCases: 3,
    ),
  );
  when(() => dashboard.fetchTodaysOverview()).thenAnswer(
    (_) async => const TodaysOverview(
      totalDueToday: 9,
      paymentsDue: 5,
      clientVisits: 6,
      followUpCalls: 7,
    ),
  );
  when(
    () => dashboard.fetchRecentCases(),
  ).thenAnswer((_) async => <RecentCase>[]);

  final pcr = _MockProfessionalCollectionRepository();
  when(() => pcr.fetchSummary()).thenAnswer((_) async => _emptyPcrSummary);

  final subscription = _MockSubscriptionRepository();
  when(() => subscription.fetchStorage()).thenAnswer((_) async => storage);

  await tester.pumpWidget(
    ProviderScope(
      overrides: [
        dashboardRepositoryProvider.overrideWithValue(dashboard),
        professionalCollectionRepositoryProvider.overrideWithValue(pcr),
        subscriptionRepositoryProvider.overrideWithValue(subscription),
      ],
      child: MaterialApp(
        locale: const Locale('en'),
        supportedLocales: AppLocalizations.supportedLocales,
        localizationsDelegates: const [
          AppLocalizations.delegate,
          GlobalMaterialLocalizations.delegate,
          GlobalWidgetsLocalizations.delegate,
          GlobalCupertinoLocalizations.delegate,
          SomaliMaterialLocalizationsDelegate(),
          SomaliCupertinoLocalizationsDelegate(),
        ],
        home: const HomeDashboardScreen(),
      ),
    ),
  );
  await tester.pumpAndSettle();
}

void main() {
  testWidgets(
    'Home shows the Storage Limit Reached banner at 100% while every normal '
    'section stays available',
    (tester) async {
      await _pump(tester, storage: _storage(usedGb: 10, limitGb: 10));

      expect(find.text('Storage Limit Reached!'), findsOneWidget);
      expect(find.text('Upgrade Storage'), findsOneWidget);

      // The app keeps working: KPIs, overview and quick actions all render.
      expect(find.text('800.00'), findsOneWidget);
      expect(find.text('Add Case'), findsOneWidget);
      expect(find.text('Record Payment'), findsOneWidget);
      expect(find.text('Add Reminder'), findsOneWidget);
      expect(find.text('Global Search'), findsOneWidget);
    },
  );

  testWidgets('Home shows no banner while storage is below the limit', (
    tester,
  ) async {
    await _pump(tester, storage: _storage(usedGb: 4, limitGb: 10));

    expect(find.text('Storage Limit Reached!'), findsNothing);
    expect(find.text('Add Case'), findsOneWidget);
  });

  testWidgets('the banner can be dismissed without affecting the dashboard', (
    tester,
  ) async {
    await _pump(tester, storage: _storage(usedGb: 10, limitGb: 10));

    await tester.tap(find.byTooltip('Dismiss'));
    await tester.pumpAndSettle();

    expect(find.text('Storage Limit Reached!'), findsNothing);
    expect(find.text('800.00'), findsOneWidget);
  });
}
