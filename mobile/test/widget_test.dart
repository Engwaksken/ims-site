import 'package:flutter_test/flutter_test.dart';

import 'package:ims_mobile/config.dart';

void main() {
  test('start page is the login page on the configured server', () {
    final uri = AppConfig.startUri;
    expect(uri.scheme, 'https');
    expect(uri.path, '/login');
    expect(uri.queryParameters['source'], 'app');
    expect(uri.host, Uri.parse(AppConfig.baseUrl).host);
  });

  test('user agent tag matches what public/js/pwa.js looks for', () {
    expect(RegExp(r'IMSApp/').hasMatch(AppConfig.userAgentTag), isTrue);
  });
}
