import 'package:flutter_test/flutter_test.dart';
import 'package:ims_mobile/web_shell.dart';
import 'package:material_ui/material_ui.dart';

/// The app's own screens on the smallest phones, on their side, and with the
/// phone's text size turned up. An overflow fails the test by itself.
void main() {
  const sizes = [Size(320, 480), Size(360, 640), Size(412, 915), Size(640, 320), Size(915, 412)];

  for (final size in sizes) {
    for (final scale in [1.0, 2.0]) {
      Future<void> show(WidgetTester tester, Widget screen) async {
        tester.view.physicalSize = size;
        tester.view.devicePixelRatio = 1;
        addTearDown(tester.view.reset);
        await tester.pumpWidget(MaterialApp(
          home: MediaQuery(
            data: MediaQueryData(size: size, textScaler: TextScaler.linear(scale)),
            child: Scaffold(body: screen),
          ),
        ));
        expect(tester.takeException(), isNull);
      }

      testWidgets('offline screen fits $size at text x$scale', (tester) async {
        var retried = false;
        await show(tester, OfflineView(onRetry: () => retried = true));
        await tester.ensureVisible(find.text('Try again'));
        await tester.pumpAndSettle();
        await tester.tap(find.text('Try again'));
        expect(retried, isTrue);
      });

      testWidgets('fingerprint screen fits $size at text x$scale', (tester) async {
        await show(tester, FingerprintView(busy: false, onFingerprint: () {}, onPassword: () {}, onTurnOff: () {}));
        await tester.ensureVisible(find.text('Turn off fingerprint sign-in on this phone'));
      });
    }
  }
}
