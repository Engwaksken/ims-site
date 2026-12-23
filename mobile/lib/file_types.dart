/// What the phone's file chooser should offer for a form's accept list.
///
/// Returns the extensions when the form takes only PDFs and photos (receipts, scanned
/// letters), so the chooser hides everything else. Null means "do not limit": Android
/// does not know every extension (csv, for example) and would grey out good files.
List<String>? chooserExtensions(List<String> acceptTypes) {
  const known = {'pdf', 'jpg', 'jpeg', 'png'};
  final wanted = acceptTypes
      .expand((t) => t.split(','))
      .map((t) => t.trim().toLowerCase())
      .where((t) => t.isNotEmpty)
      .toList();
  if (wanted.isEmpty || !wanted.every((t) => t.startsWith('.') && known.contains(t.substring(1)))) {
    return null;
  }
  return wanted.map((t) => t.substring(1)).toSet().toList();
}
