import 'package:flutter_test/flutter_test.dart';
import 'package:mobile/core/network/api_exception.dart';

void main() {
  group('ApiException.isStorageLimitReached', () {
    test('is true for the backend\'s 422 with an errors.storage entry', () {
      const e = ApiException(
        message:
            'Storage limit reached. Please free up space or purchase additional storage before uploading.',
        statusCode: 422,
        fieldErrors: {
          'storage': ['Storage limit reached.'],
        },
      );
      expect(e.isStorageLimitReached, isTrue);
    });

    test('is false for an ordinary validation error', () {
      const e = ApiException(
        message: 'The given data was invalid.',
        statusCode: 422,
        fieldErrors: {
          'file': ['The file field is required.'],
        },
      );
      expect(e.isStorageLimitReached, isFalse);
    });

    test('is false without field errors or with another status code', () {
      expect(
        const ApiException(message: 'x', statusCode: 422).isStorageLimitReached,
        isFalse,
      );
      expect(
        const ApiException(
          message: 'x',
          statusCode: 403,
          fieldErrors: {
            'storage': ['x'],
          },
        ).isStorageLimitReached,
        isFalse,
      );
      expect(const ApiException(message: 'x').isStorageLimitReached, isFalse);
    });
  });
}
