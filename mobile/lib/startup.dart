import 'dart:async';

/// Result of a start-up step, or [fallback] when it fails or takes longer than [limit].
/// The phone's secure storage can hang on the first start after installing; nothing
/// the app reads before showing the sign-in page may hold it up.
Future<T> withLimit<T>(Future<T> step, T fallback, [Duration limit = const Duration(seconds: 3)]) async {
  try {
    return await step.timeout(limit);
  } catch (_) {
    return fallback;
  }
}
