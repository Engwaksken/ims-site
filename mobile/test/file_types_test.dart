import 'package:flutter_test/flutter_test.dart';
import 'package:ims_mobile/file_types.dart';

void main() {
  test('receipt forms offer only PDFs and photos', () {
    expect(chooserExtensions(['.pdf', '.jpg', '.jpeg', '.png']), ['pdf', 'jpg', 'jpeg', 'png']);
    expect(chooserExtensions(['.PDF, .jpg']), ['pdf', 'jpg']);
  });

  test('every other form is not limited', () {
    for (final accept in [<String>[], [''], ['.pdf', '.docx'], ['.csv'], ['image/*', '.pdf'], ['pdf']]) {
      expect(chooserExtensions(accept), isNull, reason: '$accept');
    }
  });
}
