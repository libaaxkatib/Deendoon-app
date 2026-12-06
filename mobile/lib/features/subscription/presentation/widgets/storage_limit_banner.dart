import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';

import '../../../../core/theme/app_colors.dart';
import '../../../../core/theme/app_typography.dart';
import '../../../../core/widgets/app_card.dart';
import '../../../../l10n/generated/app_localizations.dart';
import '../../domain/subscription_storage.dart';
import '../providers/storage_limit_providers.dart';
import '../providers/subscription_providers.dart';

/// "Storage Limit Reached!" — an in-app, non-modal banner shown while the
/// business has used 100% of its allowance (base plan + active add-ons, as
/// reported by `GET /subscription/storage`, the same figures the backend's
/// upload gate enforces). It renders nothing while the data is loading, has
/// failed, or the business is under its limit, so it can never contradict the
/// Storage screen and never blocks anything: viewing, downloading and
/// deleting existing documents all stay available.
///
/// Not a popup: it sits at the top of a screen and can be dismissed for the
/// session ([dismissible]); it re-arms by itself once usage drops back under
/// the allowance.
///
/// [showUpgradeAction] adds the "Upgrade Storage" button that opens the
/// existing Storage screen (`/account/storage`), where the Business Owner
/// requests a 10/25/50/100 GB add-on. The Storage screen itself shows the
/// banner without the button (it is already there) and without dismissal.
class StorageLimitBanner extends ConsumerWidget {
  final bool showUpgradeAction;
  final bool dismissible;

  const StorageLimitBanner({
    super.key,
    this.showUpgradeAction = true,
    this.dismissible = true,
  });

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    ref.listen<AsyncValue<SubscriptionStorage>>(subscriptionStorageProvider, (
      previous,
      next,
    ) {
      final storage = next.valueOrNull;
      if (storage != null && !storage.isLimitReached) {
        ref.read(storageLimitBannerDismissedProvider.notifier).state = false;
      }
    });

    final storage = ref.watch(subscriptionStorageProvider).valueOrNull;
    final dismissed = ref.watch(storageLimitBannerDismissedProvider);
    if (storage == null ||
        !storage.isLimitReached ||
        (dismissible && dismissed)) {
      return const SizedBox.shrink();
    }

    final l10n = AppLocalizations.of(context);
    return Padding(
      padding: const EdgeInsets.only(bottom: 12),
      child: Semantics(
        liveRegion: true,
        child: AppCard(
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              const Icon(
                Icons.warning_amber_rounded,
                color: AppColors.danger,
                size: 22,
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      l10n.storageLimitReachedTitle,
                      style: const TextStyle(
                        color: AppColors.danger,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                    const SizedBox(height: 4),
                    Text(
                      l10n.storageLimitReachedMessage,
                      style: AppTypography.body,
                    ),
                    if (showUpgradeAction) ...[
                      const SizedBox(height: 8),
                      OutlinedButton(
                        onPressed: () => context.push('/account/storage'),
                        child: Text(l10n.storageUpgradeButton),
                      ),
                    ],
                  ],
                ),
              ),
              if (dismissible)
                IconButton(
                  icon: const Icon(Icons.close, size: 18),
                  tooltip: l10n.storageLimitBannerDismissTooltip,
                  visualDensity: VisualDensity.compact,
                  onPressed: () =>
                      ref
                              .read(
                                storageLimitBannerDismissedProvider.notifier,
                              )
                              .state =
                          true,
                ),
            ],
          ),
        ),
      ),
    );
  }
}
