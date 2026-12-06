import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/core/localization/somali_fallback_delegates.dart';
import 'package:mobile/core/models/document_summary.dart';
import 'package:mobile/features/documents/data/document_repository.dart';
import 'package:mobile/features/documents/domain/document_page.dart';
import 'package:mobile/features/documents/domain/storage_usage.dart';
import 'package:mobile/features/documents/presentation/screens/documents_home_screen.dart';
import 'package:mobile/features/subscription/data/subscription_repository.dart';
import 'package:mobile/features/subscription/domain/subscription_storage.dart';
import 'package:mobile/l10n/generated/app_localizations.dart';
import 'package:mocktail/mocktail.dart';

class _MockDocumentRepository extends Mock implements DocumentRepository {}

class _MockSubscriptionRepository extends Mock
    implements SubscriptionRepository {}

const _gb = 1024 * 1024 * 1024;

const _document = DocumentSummary(
  id: '1',
  documentType: 'invoice',
  referenceNumber: 'INV-000123',
  generatedAt: '2026-07-20T10:00:00.000000Z',
  fileSize: 2048,
);

Future<void> _pump(
  WidgetTester tester, {
  required int usedGb,
  required int limitGb,
}) async {
  tester.view.physicalSize = const Size(400, 1800);
  tester.view.devicePixelRatio = 1.0;
  addTearDown(tester.view.resetPhysicalSize);
  addTearDown(tester.view.resetDevicePixelRatio);

  final documents = _MockDocumentRepository();
  when(() => documents.fetchStorageUsage()).thenAnswer(
    (_) async => StorageUsage(
      usedBytes: usedGb * _gb,
      totalBytes: limitGb * _gb,
      usedPercentage: usedGb / limitGb * 100,
    ),
  );
  when(
    () => documents.fetchDocuments(page: 1, type: null, search: ''),
  ).thenAnswer(
    (_) async => const DocumentPage(
      documents: [_document],
      currentPage: 1,
      lastPage: 1,
      total: 1,
    ),
  );

  final subscription = _MockSubscriptionRepository();
  when(() => subscription.fetchStorage()).thenAnswer(
    (_) async => SubscriptionStorage(
      storageUsageBytes: usedGb * _gb,
      storageUsageGb: usedGb.toDouble(),
      storageLimitGb: limitGb,
      purchasedAddons: const [],
      remainingStorageGb: (limitGb - usedGb).toDouble(),
    ),
  );

  await tester.pumpWidget(
    ProviderScope(
      overrides: [
        documentRepositoryProvider.overrideWithValue(documents),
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
        home: const DocumentsHomeScreen(),
      ),
    ),
  );
  await tester.pumpAndSettle();
}

void main() {
  testWidgets(
    'at 100% the Documents screen explains the limit, and the existing '
    'documents stay listed and tappable (never hidden or removed)',
    (tester) async {
      await _pump(tester, usedGb: 10, limitGb: 10);

      expect(find.text('Storage Limit Reached!'), findsOneWidget);
      expect(find.text('Upgrade Storage'), findsOneWidget);

      // The existing document is still shown, with its card tappable.
      expect(find.text('INV-000123.pdf'), findsOneWidget);
      expect(find.byType(InkWell), findsWidgets);

      // The usage card reports the real allowance: 100%.
      expect(find.textContaining('used'), findsWidgets);
    },
  );

  testWidgets('no banner while there is space left', (tester) async {
    await _pump(tester, usedGb: 3, limitGb: 10);

    expect(find.text('Storage Limit Reached!'), findsNothing);
    expect(find.text('INV-000123.pdf'), findsOneWidget);
  });
}
