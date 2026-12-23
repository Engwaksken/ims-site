import 'package:flutter_test/flutter_test.dart';
import 'package:ims_mobile/load_failure.dart';

void main() {
  late List<bool> shown;
  late LoadFailure failure;
  setUp(() {
    shown = [];
    failure = LoadFailure(shown.add);
  });
  const later = Duration(seconds: 5);

  testWidgets('a lost connection shows the offline screen', (tester) async {
    failure.failed();
    expect(shown, isEmpty);
    await tester.pump(later);
    expect(shown, [true]);
  });

  testWidgets('a file opening after the failure never shows it', (tester) async {
    failure.failed();
    await tester.pump(const Duration(milliseconds: 300));
    failure.fileOpening();
    await tester.pump(later);
    expect(shown, isNot(contains(true)));
  });

  testWidgets('a failure reported after the file opens never shows it', (tester) async {
    failure.fileOpening();
    failure.failed();
    await tester.pump(later);
    expect(shown, isNot(contains(true)));
  });

  testWidgets('a very late file hides the offline screen again', (tester) async {
    failure.failed();
    await tester.pump(later);
    failure.fileOpening();
    expect(shown.last, isFalse);
    await tester.pump(later);
  });

  testWidgets('losing the connection after opening a file still shows it', (tester) async {
    failure.fileOpening();
    await tester.pump(later);
    failure.failed();
    await tester.pump(later);
    expect(shown.last, isTrue);
  });

  testWidgets('a new page or closing the app drops a held failure', (tester) async {
    failure.failed();
    failure.clear();
    failure.failed();
    failure.dispose();
    await tester.pump(later);
    expect(shown, isNot(contains(true)));
  });
}
