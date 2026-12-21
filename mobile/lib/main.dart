import 'package:material_ui/material_ui.dart';

import 'config.dart';
import 'web_shell.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  await AppConfig.load(); // server address from Settings > Mobile App (via /app-config)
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
