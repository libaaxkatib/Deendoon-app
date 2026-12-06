import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:mobile/core/localization/somali_fallback_delegates.dart';
import 'package:mobile/core/network/api_exception.dart';
import 'package:mobile/features/attachments/data/attachment_repository.dart';
import 'package:mobile/features/attachments/domain/attachment.dart';
import 'package:mobile/features/attachments/presentation/providers/attachment_providers.dart';
import 'package:mobile/features/attachments/presentation/screens/attachments_screen.dart';
import 'package:mobile/features/auth/domain/auth_state.dart';
import 'package:mobile/features/auth/domain/user.dart';
import 'package:mobile/features/auth/presentation/providers/auth_provider.dart';
import 'package:mobile/l10n/generated/app_localizations.dart';
import 'package:mocktail/mocktail.dart';

class _MockAttachmentRepository extends Mock implements AttachmentRepository {}

class _FakeAuthenticatedNotifier extends AuthNotifier {
  @override
  AuthState build() => const Authenticated(
    user: User(id: '01USER', name: 'Test Owner', email: 'owner@example.com'),
    token: 'test-token',
  );
}

const _existing = Attachment(
  id: '1',
  entityId: '01CUST',
  uploadedByUserId: '01USER',
  originalFilename: 'id-card.pdf',
  mimeType: 'application/pdf',
  fileSize: 2000,
  description: 'ID card',
  createdAt: '2026-08-01T00:00:00.000000Z',
);

const _backendMessage =
    'Storage limit reached. Please free up space or purchase additional storage before uploading.';

const _storageLimitError = ApiException(
  message: _backendMessage,
  statusCode: 422,
  fieldErrors: {
    'storage': ['Storage limit reached.'],
  },
);

void main() {
  late _MockAttachmentRepository repository;

  setUp(() {
    repository = _MockAttachmentRepository();
    when(
      () => repository.fetchAttachments('customers/01CUST'),
    ).thenAnswer((_) async => [_existing]);
  });

  Future<void> pumpScreen(WidgetTester tester) async {
    final router = GoRouter(
      routes: [
        GoRoute(
          path: '/',
          builder: (_, _) => const AttachmentsScreen(
            entityPathPrefix: 'customers/01CUST',
            canUpload: true,
          ),
        ),
        GoRoute(
          path: '/account/storage',
          builder: (_, _) =>
              const Scaffold(body: Center(child: Text('STORAGE SCREEN'))),
        ),
      ],
    );

    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          attachmentRepositoryProvider.overrideWithValue(repository),
          attachmentFilePickerProvider.overrideWithValue(
            () async => (path: '/tmp/new.pdf', name: 'new.pdf'),
          ),
          authProvider.overrideWith(_FakeAuthenticatedNotifier.new),
        ],
        child: MaterialApp.router(
          routerConfig: router,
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
        ),
      ),
    );
    await tester.pumpAndSettle();
  }

  void stubUpload(Object error) {
    when(
      () => repository.uploadAttachment(
        entityPathPrefix: 'customers/01CUST',
        filePath: '/tmp/new.pdf',
        fileName: 'new.pdf',
      ),
    ).thenThrow(error);
  }

  testWidgets(
    'an upload refused because storage is full shows the friendly message with '
    'Upgrade Storage, and the existing attachment stays listed',
    (tester) async {
      stubUpload(_storageLimitError);
      await pumpScreen(tester);

      await tester.tap(
        find.widgetWithText(ElevatedButton, 'Upload Attachment'),
      );
      await tester.pumpAndSettle();

      expect(
        find.text(
          'You have reached your storage limit. You cannot upload additional '
          'documents until you free up space or upgrade your storage.',
        ),
        findsOneWidget,
      );
      expect(find.widgetWithText(SnackBarAction, 'Upgrade Storage'), findsOne);

      // Never replaced by the raw server text, and nothing was removed.
      expect(find.text(_backendMessage), findsNothing);
      expect(find.text('id-card.pdf'), findsOneWidget);
      verifyNever(() => repository.deleteAttachment(any(), any()));

      // Upgrade Storage leads to the Storage screen route.
      await tester.tap(find.widgetWithText(SnackBarAction, 'Upgrade Storage'));
      await tester.pumpAndSettle();
      expect(find.text('STORAGE SCREEN'), findsOneWidget);
    },
  );

  testWidgets('any other upload error still shows the backend message inline', (
    tester,
  ) async {
    stubUpload(
      const ApiException(
        message: 'This action is unauthorized.',
        statusCode: 403,
      ),
    );
    await pumpScreen(tester);

    await tester.tap(find.widgetWithText(ElevatedButton, 'Upload Attachment'));
    await tester.pumpAndSettle();

    expect(find.text('This action is unauthorized.'), findsOneWidget);
    expect(find.text('Upgrade Storage'), findsNothing);
  });
}
