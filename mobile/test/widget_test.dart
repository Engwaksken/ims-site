import 'dart:io';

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

  test('version sent to the website is the one being built', () {
    final built = RegExp(r'^version: ([\d.]+)\+', multiLine: true).firstMatch(File('pubspec.yaml').readAsStringSync());
    expect(AppConfig.version, built?.group(1));
    expect(AppConfig.userAgentTag, 'IMSApp/${AppConfig.version}');
  });

  test('API URL rules match the server (ims_app_clean_api_url)', () {
    expect(AppConfig.cleanBaseUrl('https://ims.example.org/'), 'https://ims.example.org');
    expect(AppConfig.cleanBaseUrl(' https://ims.example.org:8443 '), 'https://ims.example.org:8443');
    expect(AppConfig.cleanBaseUrl('http://ims.example.org'), isNull);
    expect(AppConfig.cleanBaseUrl('https://ims.example.org/app'), isNull);
    expect(AppConfig.cleanBaseUrl('https://ims.example.org?x=1'), isNull);
    expect(AppConfig.cleanBaseUrl('https://user@ims.example.org'), isNull);
    expect(AppConfig.cleanBaseUrl(''), isNull);
  });
}
