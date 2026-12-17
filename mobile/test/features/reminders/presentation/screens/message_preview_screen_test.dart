import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:mobile/core/localization/somali_fallback_delegates.dart';
import 'package:mobile/features/reminders/data/reminder_repository.dart';
import 'package:mobile/features/reminders/domain/message_template.dart';
import 'package:mobile/features/reminders/presentation/screens/message_preview_screen.dart';
import 'package:mobile/l10n/generated/app_localizations.dart';
import 'package:mocktail/mocktail.dart';

class _MockReminderRepository extends Mock implements ReminderRepository {}

MessageTemplate _template(
  String name, {
  String channel = 'whatsapp',
  int? sortOrder,
}) => MessageTemplate(
  id: name,
  name: name,
  channel: channel,
  body: 'Body for $name',
  createdAt: '2026-08-01T00:00:00.000000Z',
  updatedAt: '2026-08-01T00:00:00.000000Z',
  sortOrder: sortOrder,
);

/// The approved sequence of all 18 default templates, as the backend sends it
/// (`sort_order` 10, 20, ... 180).
const _approvedSequence = <String>[
  'First Reminder',
  'Second Reminder',
  'Third Reminder',
  'Fourth Reminder',
  'Fifth Reminder',
  'Sixth Reminder',
  'Seventh Reminder',
  'Eighth Reminder',
  'Ninth Reminder',
  'Tenth Reminder',
  'Eleventh Reminder',
  'Twelfth Reminder',
  'Thirteenth Reminder',
  'Fourteenth Reminder',
  'Last Reminder',
  'Meeting Request',
  'Phone Call Follow-up',
  'Promise to Pay Confirmation',
];

List<MessageTemplate> _eighteen({
  String channel = 'whatsapp',
  bool withSortOrder = true,
}) => [
  for (var i = 0; i < _approvedSequence.length; i++)
    _template(
      _approvedSequence[i],
      channel: channel,
      sortOrder: withSortOrder ? (i + 1) * 10 : null,
    ),
];

/// A chip's position as one comparable number: reading order (top to bottom,
/// then left to right) of the chips in a wrapping layout.
double _readingPosition(WidgetTester tester, String name) {
  final offset = tester.getTopLeft(find.text(name));
  return offset.dy * 10000 + offset.dx;
}

void _expectInOrder(WidgetTester tester, List<String> names) {
  for (var i = 1; i < names.length; i++) {
    expect(
      _readingPosition(tester, names[i]),
      greaterThan(_readingPosition(tester, names[i - 1])),
      reason: '"${names[i]}" should come after "${names[i - 1]}"',
    );
  }
}

Future<void> _pumpScreen(
  WidgetTester tester,
  _MockReminderRepository repository,
) async {
  final router = GoRouter(
    initialLocation: '/send',
    routes: [
      GoRoute(
        path: '/send',
        builder: (_, _) => const MessagePreviewScreen(reminderId: '1'),
      ),
    ],
  );

  await tester.pumpWidget(
    ProviderScope(
      overrides: [reminderRepositoryProvider.overrideWithValue(repository)],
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

void main() {
  late _MockReminderRepository mockRepository;

  setUp(() {
    mockRepository = _MockReminderRepository();
  });

  testWidgets(
    'renders the 7 default templates in the approved document order, not alphabetically',
    (tester) async {
      // Seeded intentionally out of order (and the backend itself returns
      // them alphabetically, per MessageTemplateService::forChannel) to
      // prove the screen re-sorts rather than trusting fetch order.
      when(
        () => mockRepository.fetchMessageTemplates(channel: 'whatsapp'),
      ).thenAnswer(
        (_) async => [
          _template('Promise to Pay Confirmation'),
          _template('Last Reminder'),
          _template('First Reminder'),
          _template('Third Reminder'),
          _template('Phone Call Follow-up'),
          _template('Meeting Request'),
          _template('Second Reminder'),
        ],
      );

      await _pumpScreen(tester, mockRepository);

      final order = [
        'First Reminder',
        'Second Reminder',
        'Third Reminder',
        'Last Reminder',
        'Meeting Request',
        'Phone Call Follow-up',
        'Promise to Pay Confirmation',
      ];
      final positions = order
          .map((name) => tester.getTopLeft(find.text(name)).dy)
          .toList();
      for (var i = 1; i < positions.length; i++) {
        expect(
          positions[i],
          greaterThanOrEqualTo(positions[i - 1]),
          reason: '"${order[i]}" should not appear before "${order[i - 1]}"',
        );
      }
    },
  );

  testWidgets(
    'Send via WhatsApp is disabled until a template has rendered, then enabled',
    (tester) async {
      // "Send" now launches the device's own WhatsApp app (like the existing
      // Call action) instead of calling a backend endpoint, so this only
      // asserts enablement — actually tapping through to launchUrl would hit
      // a real platform channel, which none of this app's other launch-based
      // actions (Call, Navigate) exercise in widget tests either.
      when(
        () => mockRepository.fetchMessageTemplates(channel: 'whatsapp'),
      ).thenAnswer((_) async => [_template('First Reminder')]);
      when(
        () => mockRepository.renderMessage(
          templateId: 'First Reminder',
          reminderId: '1',
        ),
      ).thenAnswer(
        (_) async => {
          'rendered_text':
              'Mudane/Marwo Hodan Store, waxaad leedahay deyn dhan 200.00.',
          'recipient_name': 'Hodan Store',
          'recipient_phone': '254712345678',
        },
      );

      await _pumpScreen(tester, mockRepository);

      final buttonBefore = tester.widget<ElevatedButton>(
        find.widgetWithText(ElevatedButton, 'Send via WhatsApp'),
      );
      expect(buttonBefore.onPressed, isNull);

      await tester.tap(find.text('First Reminder'));
      await tester.pumpAndSettle();

      expect(
        find.text(
          'Mudane/Marwo Hodan Store, waxaad leedahay deyn dhan 200.00.',
        ),
        findsOneWidget,
      );
      final buttonAfter = tester.widget<ElevatedButton>(
        find.widgetWithText(ElevatedButton, 'Send via WhatsApp'),
      );
      expect(buttonAfter.onPressed, isNotNull);
    },
  );

  testWidgets(
    'Fix #23: passes the phoneNumberId chosen on Reminder Detail through to render',
    (tester) async {
      when(
        () => mockRepository.fetchMessageTemplates(channel: 'whatsapp'),
      ).thenAnswer((_) async => [_template('First Reminder')]);
      when(
        () => mockRepository.renderMessage(
          templateId: 'First Reminder',
          reminderId: '1',
          phoneNumberId: 'p2',
        ),
      ).thenAnswer(
        (_) async => {
          'rendered_text': 'Hello',
          'recipient_name': 'Hodan Store',
          'recipient_phone': '254799999999',
        },
      );

      final router = GoRouter(
        initialLocation: '/send',
        routes: [
          GoRoute(
            path: '/send',
            builder: (_, _) => const MessagePreviewScreen(
              reminderId: '1',
              phoneNumberId: 'p2',
            ),
          ),
        ],
      );
      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            reminderRepositoryProvider.overrideWithValue(mockRepository),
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

      await tester.tap(find.text('First Reminder'));
      await tester.pumpAndSettle();

      verify(
        () => mockRepository.renderMessage(
          templateId: 'First Reminder',
          reminderId: '1',
          phoneNumberId: 'p2',
        ),
      ).called(1);
      expect(find.text('254799999999'), findsOneWidget);
    },
  );

  testWidgets(
    'shows all 18 templates in the backend sequence (sort_order), whatever order they arrive in',
    (tester) async {
      // Shuffled on arrival (the backend used to return them alphabetically)
      // to prove the screen follows `sort_order`, not the fetch order.
      final shuffled = [..._eighteen()]..shuffle();
      when(
        () => mockRepository.fetchMessageTemplates(channel: 'whatsapp'),
      ).thenAnswer((_) async => shuffled);

      await _pumpScreen(tester, mockRepository);

      for (final name in _approvedSequence) {
        expect(find.text(name), findsOneWidget, reason: '$name is shown');
      }
      _expectInOrder(tester, _approvedSequence);
      // The new reminders sit between the Third and the Last Reminder.
      expect(
        _readingPosition(tester, 'Fourteenth Reminder'),
        lessThan(_readingPosition(tester, 'Last Reminder')),
      );
    },
  );

  testWidgets(
    'the sequence follows sort_order, not the legacy seven-name list',
    (tester) async {
      // A sort_order that deliberately differs from the legacy list order.
      when(
        () => mockRepository.fetchMessageTemplates(channel: 'whatsapp'),
      ).thenAnswer(
        (_) async => [
          _template('First Reminder', sortOrder: 30),
          _template('Second Reminder', sortOrder: 20),
          _template('Third Reminder', sortOrder: 10),
        ],
      );

      await _pumpScreen(tester, mockRepository);

      _expectInOrder(tester, [
        'Third Reminder',
        'Second Reminder',
        'First Reminder',
      ]);
    },
  );

  testWidgets(
    'a template outside the sequence (no sort_order) comes after the sequenced ones, in backend order',
    (tester) async {
      when(
        () => mockRepository.fetchMessageTemplates(channel: 'whatsapp'),
      ).thenAnswer(
        (_) async => [
          _template('Custom B'),
          _template('Custom A'),
          _template('Fourth Reminder', sortOrder: 40),
          _template('First Reminder', sortOrder: 10),
        ],
      );

      await _pumpScreen(tester, mockRepository);

      _expectInOrder(tester, [
        'First Reminder',
        'Fourth Reminder',
        'Custom B',
        'Custom A',
      ]);
    },
  );

  testWidgets(
    'an older API response without sort_order still uses the original seven-template order',
    (tester) async {
      when(
        () => mockRepository.fetchMessageTemplates(channel: 'whatsapp'),
      ).thenAnswer(
        (_) async => [
          // Alphabetical, exactly as the old backend returned them.
          _template('First Reminder'),
          _template('Last Reminder'),
          _template('Meeting Request'),
          _template('Phone Call Follow-up'),
          _template('Promise to Pay Confirmation'),
          _template('Second Reminder'),
          _template('Third Reminder'),
          _template('Zzz Unknown'),
        ],
      );

      await _pumpScreen(tester, mockRepository);

      _expectInOrder(tester, [
        'First Reminder',
        'Second Reminder',
        'Third Reminder',
        'Last Reminder',
        'Meeting Request',
        'Phone Call Follow-up',
        'Promise to Pay Confirmation',
        'Zzz Unknown',
      ]);
    },
  );

  testWidgets(
    'a new reminder can be selected and previewed like any other (render is called with its id)',
    (tester) async {
      when(
        () => mockRepository.fetchMessageTemplates(channel: 'whatsapp'),
      ).thenAnswer((_) async => _eighteen());
      when(
        () => mockRepository.renderMessage(
          templateId: 'Fourteenth Reminder',
          reminderId: '1',
        ),
      ).thenAnswer(
        (_) async => {
          'rendered_text':
              'Walaal Hodan Store, tani waa ogeysiiska ugu dambeeya.',
          'recipient_name': 'Hodan Store',
          'recipient_phone': '254712345678',
        },
      );

      await _pumpScreen(tester, mockRepository);
      await tester.ensureVisible(find.text('Fourteenth Reminder'));
      await tester.tap(find.text('Fourteenth Reminder'));
      await tester.pumpAndSettle();

      verify(
        () => mockRepository.renderMessage(
          templateId: 'Fourteenth Reminder',
          reminderId: '1',
        ),
      ).called(1);
      // With 18 chips the preview card sits further down the list.
      final preview = find.text(
        'Walaal Hodan Store, tani waa ogeysiiska ugu dambeeya.',
      );
      await tester.scrollUntilVisible(
        preview,
        200,
        scrollable: find.byType(Scrollable).first,
      );
      expect(preview, findsOneWidget);
      final sendButton = find.widgetWithText(
        ElevatedButton,
        'Send via WhatsApp',
      );
      await tester.scrollUntilVisible(
        sendButton,
        200,
        scrollable: find.byType(Scrollable).first,
      );
      expect(tester.widget<ElevatedButton>(sendButton).onPressed, isNotNull);
    },
  );

  testWidgets('the SMS channel lists the same 18 templates in the same order', (
    tester,
  ) async {
    when(
      () => mockRepository.fetchMessageTemplates(channel: 'whatsapp'),
    ).thenAnswer((_) async => _eighteen());
    when(
      () => mockRepository.fetchMessageTemplates(channel: 'sms'),
    ).thenAnswer((_) async => _eighteen(channel: 'sms'));

    await _pumpScreen(tester, mockRepository);
    await tester.tap(find.text('SMS'));
    await tester.pumpAndSettle();

    verify(
      () => mockRepository.fetchMessageTemplates(channel: 'sms'),
    ).called(1);
    for (final name in _approvedSequence) {
      expect(find.text(name), findsOneWidget, reason: '$name is shown (SMS)');
    }
    _expectInOrder(tester, _approvedSequence);
  });
}
