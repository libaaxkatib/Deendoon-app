import 'package:flutter_riverpod/flutter_riverpod.dart';

/// Whether the Business Owner has dismissed the "Storage Limit Reached!"
/// banner during this session. Keeps the banner from nagging: it stays
/// visible (non-modal) until dismissed, never re-opens as a popup, and
/// re-arms by itself once the business is back under its allowance (see
/// `StorageLimitBanner`). Reset on logout with the other tenant-scoped state.
final storageLimitBannerDismissedProvider = StateProvider<bool>((ref) => false);
