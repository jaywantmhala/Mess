import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:vendor_app/widgets/driver_duty_verification_sheet.dart';

void main() {
  group('DriverDutyVerificationSheet', () {
    testWidgets('requires meter photo and selfie before enabling Online submit',
        (WidgetTester tester) async {
      await tester.pumpWidget(
        const MaterialApp(
          home: Scaffold(
            body: DriverDutyVerificationSheet(goingOnline: true),
          ),
        ),
      );

      expect(find.text('Start Duty Verification'), findsOneWidget);
      expect(find.text('Gadi Meter Photo'), findsOneWidget);
      expect(find.text('Driver Selfie'), findsOneWidget);

      final buttonFinder = find.widgetWithText(
        ElevatedButton,
        'Capture Meter Photo & Selfie First',
      );
      expect(buttonFinder, findsOneWidget);
      final btn = tester.widget<ElevatedButton>(buttonFinder);
      expect(btn.onPressed, isNull);
    });

    testWidgets('displays End Duty Verification copy when going Offline',
        (WidgetTester tester) async {
      await tester.pumpWidget(
        const MaterialApp(
          home: Scaffold(
            body: DriverDutyVerificationSheet(goingOnline: false),
          ),
        ),
      );

      expect(find.text('End Duty Verification'), findsOneWidget);
      expect(
        find.text('Capture vehicle meter photo & selfie to go Offline'),
        findsOneWidget,
      );
    });
  });
}
