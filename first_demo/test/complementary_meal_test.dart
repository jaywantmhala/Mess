import 'package:flutter_test/flutter_test.dart';
import 'package:first_demo/models/cart.dart';
import 'package:first_demo/models/subscription_plan.dart';
import 'package:first_demo/services/hotel_service.dart';

void main() {
  group('SubscriptionPlan 15-day exclusion & complementary metadata', () {
    test('detects 15-day plan by duration or plan name', () {
      final plan15ByDuration = SubscriptionPlan.fromJson({
        'id': 10,
        'sub_area_id': 1,
        'plan_name': 'Half Month Plan',
        'price': 99,
        'duration': 15,
        'total_deliveries': 15,
        'meals_per_day': 1,
        'meal_type': 'VEG',
        'delivery_time_slot': 'LUNCH',
        'discount': 0,
        'delivery_charge': 0,
        'is_active': 1,
      });

      final plan15ByName = SubscriptionPlan.fromJson({
        'id': 11,
        'sub_area_id': 1,
        'plan_name': '15 Days Saver Plan',
        'price': 99,
        'duration': 14,
        'total_deliveries': 14,
        'meals_per_day': 1,
        'meal_type': 'VEG',
        'delivery_time_slot': 'LUNCH',
        'discount': 0,
        'delivery_charge': 0,
        'is_active': 1,
      });

      final plan7 = SubscriptionPlan.fromJson({
        'id': 2,
        'sub_area_id': 1,
        'plan_name': '7 Days Trial',
        'price': 49,
        'duration': 7,
        'total_deliveries': 7,
        'meals_per_day': 1,
        'meal_type': 'VEG',
        'delivery_time_slot': 'LUNCH',
        'discount': 0,
        'delivery_charge': 0,
        'is_active': 1,
      });

      expect(plan15ByDuration.isFifteenDayPlan, isTrue);
      expect(plan15ByName.isFifteenDayPlan, isTrue);
      expect(plan7.isFifteenDayPlan, isFalse);
      expect(plan7.complementaryMeals, 1);
    });
  });

  group('ComplementaryMealStatus vendor lock', () {
    test('allows any vendor on non-complementary meals', () {
      const status = ComplementaryMealStatus(
        isComplementaryMealNext: false,
        lockedVendorId: 42,
        lockedHotelName: 'Annapurna Mess',
      );
      expect(status.isHotelLockedOut(99), isFalse);
      expect(status.isHotelLockedOut(42), isFalse);
    });

    test('locks to previous meal vendor only on complementary meal', () {
      const status = ComplementaryMealStatus(
        isComplementaryMealNext: true,
        lockedVendorId: 42,
        lockedHotelId: 7,
        lockedHotelName: 'Annapurna Mess',
      );
      expect(status.isHotelLockedOut(42), isFalse);
      expect(status.isHotelLockedOut(99), isTrue);
    });
  });

  group('CartSummary complementary meal pricing', () {
    test('preserves ₹0 tiffin charge & grand total for complementary meal', () {
      final summary = CartSummary.fromJson({
        'items': [],
        'hotel': {'id': 7, 'vendor_id': 42, 'name': 'Annapurna Mess'},
        'total_quantity': 1,
        'subtotal': '0.00',
        'original_subtotal': '120.00',
        'delivery_fee': '0.00',
        'tax_amount': '0.00',
        'grand_total': '0.00',
        'tiffin_charge': '0.00',
        'is_complementary_meal': true,
        'complementary_vendor_mismatch': true,
        'locked_vendor_id': 99,
        'locked_hotel_id': 12,
        'locked_hotel_name': 'Shree Mess',
      });

      expect(summary.isComplementaryMeal, isTrue);
      expect(summary.tiffinCharge, 0.0);
      expect(summary.grandTotal, 0.0);
      expect(summary.originalSubtotal, 120.0);
      expect(summary.complementaryVendorMismatch, isTrue);
      expect(summary.lockedHotelName, 'Shree Mess');
    });
  });

  group('Monthly 2-day / 7-day short-plan restriction', () {
    test('identifies 2-day & 7-day plans as short trial plans and >=30 days as monthly+', () {
      final plan2 = SubscriptionPlan.fromJson({
        'id': 1,
        'sub_area_id': 1,
        'plan_name': '2 Days Starter',
        'price': 99,
        'duration': 2,
        'total_deliveries': 2,
        'meals_per_day': 1,
        'meal_type': 'VEG',
        'delivery_time_slot': 'LUNCH',
        'discount': 0,
        'delivery_charge': 0,
        'is_active': 1,
        'is_eligible': false,
        'ineligible_reason': 'Already used 2/7 Days plan this month',
      });

      final plan7 = SubscriptionPlan.fromJson({
        'id': 2,
        'sub_area_id': 1,
        'plan_name': '7 Days Weekly',
        'price': 399,
        'duration': 7,
        'total_deliveries': 7,
        'meals_per_day': 1,
        'meal_type': 'VEG',
        'delivery_time_slot': 'LUNCH',
        'discount': 0,
        'delivery_charge': 0,
        'is_active': 1,
        'is_eligible': false,
      });

      final plan30 = SubscriptionPlan.fromJson({
        'id': 3,
        'sub_area_id': 1,
        'plan_name': '30 Days Monthly Plan',
        'price': 1499,
        'duration': 30,
        'total_deliveries': 30,
        'meals_per_day': 1,
        'meal_type': 'VEG',
        'delivery_time_slot': 'LUNCH',
        'discount': 0,
        'delivery_charge': 0,
        'is_active': 1,
        'is_eligible': true,
      });

      expect(plan2.isShortTrialPlan, isTrue);
      expect(plan2.effectiveValidityDays, 15);
      expect(plan2.isFifteenDayPlan, isFalse);
      expect(plan2.isEligible, isFalse);
      expect(plan7.isShortTrialPlan, isTrue);
      expect(plan7.effectiveValidityDays, 15);
      expect(plan7.isFifteenDayPlan, isFalse);
      expect(plan7.isEligible, isFalse);
      expect(plan30.isShortTrialPlan, isFalse);
      expect(plan30.effectiveValidityDays, 30);
      expect(plan30.isEligible, isTrue);
    });

    test('keeps 2-day and 7-day plans visible & valid for 15 days when duration is 15', () {
      final plan2With15Validity = SubscriptionPlan.fromJson({
        'id': 1,
        'sub_area_id': 1,
        'plan_name': '2 Days Plan',
        'price': 99,
        'duration': 15,
        'total_deliveries': 2,
        'meals_per_day': 1,
        'meal_type': 'VEG',
        'delivery_time_slot': 'LUNCH',
        'discount': 0,
        'delivery_charge': 0,
        'is_active': 1,
      });

      final plan7With15Validity = SubscriptionPlan.fromJson({
        'id': 2,
        'sub_area_id': 1,
        'plan_name': '7 Days Plan',
        'price': 399,
        'duration': 15,
        'total_deliveries': 7,
        'meals_per_day': 1,
        'meal_type': 'VEG',
        'delivery_time_slot': 'LUNCH',
        'discount': 0,
        'delivery_charge': 0,
        'is_active': 1,
      });

      expect(plan2With15Validity.isFifteenDayPlan, isFalse);
      expect(plan2With15Validity.isShortTrialPlan, isTrue);
      expect(plan2With15Validity.effectiveValidityDays, 15);

      expect(plan7With15Validity.isFifteenDayPlan, isFalse);
      expect(plan7With15Validity.isShortTrialPlan, isTrue);
      expect(plan7With15Validity.effectiveValidityDays, 15);
    });

    test('MonthlyPlanRestriction parses backend calendar-month lock payload', () {
      final restr = MonthlyPlanRestriction.fromJson({
        'short_plan_used_this_month': true,
        'monthly_only_required': true,
        'used_short_plan_name': '2 Days Starter',
        'used_short_plan_date': '2026-12-02',
        'eligible_from_next_month': '2027-01-01',
        'restriction_message': 'Choose 30 Days plan for this month.',
      });

      expect(restr.shortPlanUsedThisMonth, isTrue);
      expect(restr.monthlyOnlyRequired, isTrue);
      expect(restr.usedShortPlanName, '2 Days Starter');
      expect(restr.eligibleFromNextMonth, '2027-01-01');
      expect(restr.restrictionMessage, 'Choose 30 Days plan for this month.');
    });
  });
}
