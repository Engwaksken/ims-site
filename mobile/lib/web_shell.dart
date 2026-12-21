import 'dart:io' show Platform;

import 'package:file_picker/file_picker.dart';
import 'package:flutter/services.dart' show SystemNavigator;
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';
import 'package:webview_flutter/webview_flutter.dart';
import 'package:webview_flutter_android/webview_flutter_android.dart';

import 'config.dart';

/// First version of the app: the IMS website in a branded native shell.
/// Pages, sign-in and permissions all stay on the server; the shell adds a
/// loading bar, an offline screen, the Android back button, outside links in
/// the phone's browser, and file uploads on Android.
class WebShell extends StatefulWidget {
  const WebShell({super.key, required this.startUri});

  final Uri startUri;

  @override
  State<WebShell> createState() => _WebShellState();
}

class _WebShellState extends State<WebShell> {
  late final WebViewController _controller;
  int _progress = 0;
  bool _offline = false;

  @override
  void initState() {
    super.initState();
    _controller = WebViewController()
      ..setJavaScriptMode(JavaScriptMode.unrestricted)
      ..setBackgroundColor(Colors.white)
      ..setNavigationDelegate(NavigationDelegate(
        onProgress: (p) => setState(() => _progress = p),
        onPageStarted: (_) => setState(() => _offline = false),
        onWebResourceError: (error) {
          // Only a failed page load means "offline"; a missing image does not.
          if (error.isForMainFrame ?? true) setState(() => _offline = true);
        },
        onNavigationRequest: _onNavigationRequest,
      ));
    _setUp();
  }

  Future<void> _setUp() async {
    final ua = await _controller.getUserAgent();
    await _controller.setUserAgent('${ua ?? ''} ${AppConfig.userAgentTag}'.trim());

    final platform = _controller.platform;
    if (platform is AndroidWebViewController) {
      // <input type="file"> does nothing in an Android WebView without this.
      await platform.setOnShowFileSelector(_pickFiles);
      await platform.setMediaPlaybackRequiresUserGesture(true);
    }
    await _controller.loadRequest(widget.startUri);
  }

  bool _isOwnSite(Uri uri) => uri.host == Uri.parse(AppConfig.baseUrl).host;

  Future<NavigationDecision> _onNavigationRequest(NavigationRequest request) async {
    final uri = Uri.tryParse(request.url);
    if (uri == null) return NavigationDecision.prevent;
    if (uri.scheme == 'about' || uri.scheme == 'data' || uri.scheme == 'blob') {
      return NavigationDecision.navigate;
    }
    if ((uri.scheme == 'https' || uri.scheme == 'http') && _isOwnSite(uri)) {
      return NavigationDecision.navigate;
    }
    // mailto:, tel:, WhatsApp, Google Meet and every other website: hand to the phone.
    await launchUrl(uri, mode: LaunchMode.externalApplication);
    return NavigationDecision.prevent;
  }

  Future<List<String>> _pickFiles(FileSelectorParams params) async {
    final files = await FilePicker.pickFiles(
      type: params.acceptTypes.every((t) => t.startsWith('image/')) && params.acceptTypes.isNotEmpty
          ? FileType.image
          : FileType.any,
    );
    final uris = files.map((f) => f.uri.toString()).toList();
    return params.mode == FileSelectorMode.openMultiple ? uris : uris.take(1).toList();
  }

  Future<void> _retry() async {
    setState(() => _offline = false);
    final current = await _controller.currentUrl();
    await _controller.loadRequest(current != null ? Uri.parse(current) : widget.startUri);
  }

  @override
  Widget build(BuildContext context) {
    return PopScope(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) async {
        if (didPop) return;
        if (await _controller.canGoBack()) {
          await _controller.goBack();
        } else if (Platform.isAndroid) {
          await SystemNavigator.pop();
        }
      },
      child: Scaffold(
        backgroundColor: Colors.white,
        body: SafeArea(
          child: Stack(
            children: [
              WebViewWidget(controller: _controller),
              if (_progress < 100 && !_offline)
                LinearProgressIndicator(
                  value: _progress / 100,
                  minHeight: 3,
                  color: AppConfig.brand,
                  backgroundColor: Colors.transparent,
                ),
              if (_offline) _OfflineView(onRetry: _retry),
            ],
          ),
        ),
      ),
    );
  }
}

class _OfflineView extends StatelessWidget {
  const _OfflineView({required this.onRetry});

  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    return ColoredBox(
      color: Colors.white,
      child: Center(
        child: Padding(
          padding: const EdgeInsets.all(32),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              ClipRRect(
                borderRadius: BorderRadius.circular(16),
                child: Image.asset('assets/branding/icon.png', width: 72, height: 72),
              ),
              const SizedBox(height: 16),
              Text('You are offline', style: Theme.of(context).textTheme.titleLarge),
              const SizedBox(height: 8),
              const Text(
                'Check your Wi-Fi or mobile data, then try again.',
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 20),
              FilledButton.icon(
                onPressed: onRetry,
                icon: const Icon(Icons.refresh),
                label: const Text('Try again'),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
