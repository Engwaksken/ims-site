import 'dart:async';

import 'package:flutter_test/flutter_test.dart';
import 'package:ims_mobile/startup.dart';

void main() {
  const short = Duration(milliseconds: 20);

  test('a step that never answers gives the fallback', () async {
    expect(await withLimit<String?>(Completer<String?>().future, null, short), isNull);
    expect(await withLimit(Completer<bool>().future, false, short), isFalse);
  });

  test('a step that fails gives the fallback', () async {
    expect(await withLimit(Future<bool>.error(StateError('storage')), false, short), isFalse);
  });

  test('a step that answers in time is used', () async {
    expect(await withLimit(Future.value('key'), 'none', short), 'key');
  });
}
