import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../../core/network/api_exception.dart';
import '../../../../l10n/generated/app_localizations.dart';
import '../providers/subscription_providers.dart';

/// Shared handling for an upload (or document generation) that the backend
/// refused because the storage allowance is used up — HTTP 422 with an
/// `errors.storage` entry (see [ApiException.isStorageLimitReached]).
///
/// Returns false when [error] is anything else, so a call site can fall
/// through to its own error handling:
///
/// ```dart
/// } on ApiException catch (e) {
///   if (showStorageLimitFeedback(context, ref, e)) return;
///   ...existing handling...
/// }
/// ```
///
/// When it is a storage-limit refusal it shows one clear snackbar — the same
/// "Storage Limit Reached" wording as the banner — with an "Upgrade Storage"
/// action that opens the existing Storage screen, and refreshes the storage
/// figures so the banner appears right away. It never deletes or changes
/// anything.
bool showStorageLimitFeedback(
  BuildContext context,
  WidgetRef ref,
  Object error,
) {
  if (error is! ApiException || !error.isStorageLimitReached) return false;

  ref.invalidate(subscriptionStorageProvider);
  if (!context.mounted) return true;

  final l10n = AppLocalizations.of(context);
  final router = GoRouter.of(context);
  ScaffoldMessenger.of(context)
    ..hideCurrentSnackBar()
    ..showSnackBar(
      SnackBar(
        content: Text(l10n.storageLimitReachedMessage),
        duration: const Duration(seconds: 8),
        action: SnackBarAction(
          label: l10n.storageUpgradeButton,
          onPressed: () => router.push('/account/storage'),
        ),
      ),
    );
  return true;
}
