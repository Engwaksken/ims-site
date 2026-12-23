import 'dart:async';

/// Decides when a failed page load means "You are offline".
///
/// Opening a PDF or another file also ends the page load, and Android can report that as
/// a failure just before (or after) it hands the file over (android FileOpener.kt). So a
/// failure is held for a moment, and dropped when a file turns out to be opening.
class LoadFailure {
  LoadFailure(this.onChanged);

  static const hold = Duration(milliseconds: 900);

  /// Called with true to show the offline screen, false to hide it.
  final void Function(bool offline) onChanged;

  Timer? _held;
  Timer? _opening;

  void failed() {
    if (_opening?.isActive ?? false) return;
    _held?.cancel();
    _held = Timer(hold, () => onChanged(true));
  }

  void fileOpening() {
    _opening?.cancel();
    _opening = Timer(hold, () {});
    clear();
  }

  /// A new page started, or the person asked to try again.
  void clear() {
    _held?.cancel();
    onChanged(false);
  }

  void dispose() {
    _held?.cancel();
    _opening?.cancel();
  }
}
