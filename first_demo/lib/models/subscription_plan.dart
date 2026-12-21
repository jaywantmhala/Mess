// lib/models/subscription_plan.dart
class SubscriptionPlan {
  final int id;
  final int subAreaId;
  final String planName;
  final String? description;
  final double price;
  final int duration;
  final int totalDeliveries;
  final int mealsPerDay;
  final String mealType;
  final String deliveryTimeSlot;
  final double discount;
  final double deliveryCharge;
  final double tiffinCharge;
  final double originalTiffinCharge;
  final double discountPercentage;
  final bool isActive;
  final int complementaryMeals;
  final bool isEligible;
  final String? ineligibleReason;
  final int baseDuration;
  final int validityDays;
  final bool isCalendarMonthly;
  final String? calendarMonthLabel;
  final bool? serverIsShortTrialPlan;
  /// Distance in km from the customer's address to this plan's sub-area.
  /// Null means distance is unknown (e.g. fallback plans with no GPS data).
  final double? distanceKm;

  bool get hasDiscount => originalTiffinCharge > tiffinCharge && originalTiffinCharge > 0;
  bool get isFifteenDayPlan {
    final effectiveDur = baseDuration > 0 ? baseDuration : duration;
    if (isCalendarMonthly || effectiveDur >= 28) return false;
    if (effectiveDur == 15) return true;
    if (effectiveDur <= 0 && totalDeliveries == 15) return true;
    return RegExp(r'\b15\s*-?\s*day', caseSensitive: false).hasMatch(planName);
  }
  bool get isShortTrialPlan {
    if (serverIsShortTrialPlan != null) return serverIsShortTrialPlan!;
    final effectiveBase = baseDuration > 0 ? baseDuration : duration;
    if (isCalendarMonthly || effectiveBase >= 28) return false;
    if (effectiveBase > 0) {
      return effectiveBase < 28;
    }
    if (totalDeliveries > 0 && totalDeliveries < 28) {
      return true;
    }
    return RegExp(r'\b(2|3|5|7|10|14|15)\s*-?\s*day', caseSensitive: false).hasMatch(planName);
  }
  int get effectiveValidityDays {
    if (validityDays > 0) return validityDays;
    if (duration == 30) {
      final now = DateTime.now();
      return DateTime(now.year, now.month + 1, 0).day;
    }
    return duration;
  }

  const SubscriptionPlan({
    required this.id,
    required this.subAreaId,
    required this.planName,
    this.description,
    required this.price,
    required this.duration,
    required this.totalDeliveries,
    required this.mealsPerDay,
    required this.mealType,
    required this.deliveryTimeSlot,
    required this.discount,
    required this.deliveryCharge,
    this.tiffinCharge = 50.0,
    this.originalTiffinCharge = 0.0,
    this.discountPercentage = 0.0,
    required this.isActive,
    this.complementaryMeals = 0,
    this.isEligible = true,
    this.ineligibleReason,
    this.baseDuration = 0,
    this.validityDays = 0,
    this.isCalendarMonthly = false,
    this.calendarMonthLabel,
    this.serverIsShortTrialPlan,
    this.distanceKm,
  });

  factory SubscriptionPlan.fromJson(Map<String, dynamic> json) {
    final parsedDuration = int.tryParse(json['duration'].toString()) ?? 0;
    final parsedBaseDuration = int.tryParse((json['base_duration'] ?? parsedDuration).toString()) ?? parsedDuration;
    final parsedValidityDays = int.tryParse((json['validity_days'] ?? parsedDuration).toString()) ?? parsedDuration;
    final defaultComp = (parsedBaseDuration > 0 && parsedBaseDuration < 28) ? 0 : 1;
    return SubscriptionPlan(
      id: int.tryParse(json['id'].toString()) ?? 0,
      subAreaId: int.tryParse(json['sub_area_id'].toString()) ?? 0,
      planName: json['plan_name'] as String? ?? '',
      description: json['description'] as String?,
      price: double.tryParse(json['price'].toString()) ?? 0.0,
      duration: parsedDuration,
      totalDeliveries: int.tryParse(json['total_deliveries'].toString()) ?? 0,
      mealsPerDay: int.tryParse(json['meals_per_day'].toString()) ?? 1,
      mealType: json['meal_type'] as String? ?? 'VEG',
      deliveryTimeSlot: json['delivery_time_slot'] as String? ?? '',
      discount: double.tryParse(json['discount'].toString()) ?? 0.0,
      deliveryCharge: double.tryParse(json['delivery_charge'].toString()) ?? 0.0,
      tiffinCharge: double.tryParse((json['tiffin_charge'] ?? 50.0).toString()) ?? 50.0,
      originalTiffinCharge: double.tryParse((json['original_tiffin_charge'] ?? 0.0).toString()) ?? 0.0,
      discountPercentage: double.tryParse((json['discount_percentage'] ?? 0.0).toString()) ?? 0.0,
      isActive: int.tryParse(json['is_active'].toString()) == 1 || json['is_active'] == true,
      complementaryMeals: int.tryParse((json['complementary_meals'] ?? defaultComp).toString()) ?? defaultComp,
      isEligible: json['is_eligible'] == null
          ? true
          : (json['is_eligible'] == true || json['is_eligible'] == 1 || json['is_eligible'] == '1'),
      ineligibleReason: json['ineligible_reason'] as String?,
      baseDuration: parsedBaseDuration,
      validityDays: parsedValidityDays,
      isCalendarMonthly: json['is_calendar_monthly'] == true || json['is_calendar_monthly'] == 1 || parsedBaseDuration == 30,
      calendarMonthLabel: json['calendar_month_label'] as String?,
      serverIsShortTrialPlan: json['is_short_trial_plan'] == null
          ? null
          : (json['is_short_trial_plan'] == true || json['is_short_trial_plan'] == 1),
      distanceKm: json['distance_km'] != null ? double.tryParse(json['distance_km'].toString()) : null,
    );
  }
}

class MonthlyPlanRestriction {
  final bool shortPlanUsedThisMonth;
  final bool monthlyOnlyRequired;
  final String? usedShortPlanName;
  final String? usedShortPlanDate;
  final String? eligibleFromNextMonth;
  final String? restrictionMessage;

  const MonthlyPlanRestriction({
    this.shortPlanUsedThisMonth = false,
    this.monthlyOnlyRequired = false,
    this.usedShortPlanName,
    this.usedShortPlanDate,
    this.eligibleFromNextMonth,
    this.restrictionMessage,
  });

  factory MonthlyPlanRestriction.fromJson(Map<String, dynamic> json) {
    final used = json['short_plan_used_this_month'] == true ||
        json['short_plan_used_this_month'] == 1;
    final reqMonthly = json['monthly_only_required'] == true ||
        json['monthly_only_required'] == 1 ||
        used;
    return MonthlyPlanRestriction(
      shortPlanUsedThisMonth: used,
      monthlyOnlyRequired: reqMonthly,
      usedShortPlanName: json['used_short_plan_name'] as String?,
      usedShortPlanDate: json['used_short_plan_date'] as String?,
      eligibleFromNextMonth: json['eligible_from_next_month'] as String?,
      restrictionMessage: json['restriction_message'] as String?,
    );
  }
}
