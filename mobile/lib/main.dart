import 'package:material_ui/material_ui.dart';

import 'config.dart';
import 'web_shell.dart';

void main() {
  WidgetsFlutterBinding.ensureInitialized();
  runApp(const ImsApp());
}

class ImsApp extends StatelessWidget {
  const ImsApp({super.key});

  @override
  Widget build(BuildContext context) {
    return MaterialApp(
      title: AppConfig.appName,
      debugShowCheckedModeBanner: false,
      theme: ThemeData(
        colorScheme: ColorScheme.fromSeed(seedColor: AppConfig.brand),
        useMaterial3: true,
      ),
      home: WebShell(startUri: AppConfig.startUri),
    );
  }
}
