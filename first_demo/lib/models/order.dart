// lib/models/order.dart

class OrderResult {
  final int orderId;
  final double grandTotal;
  final double walletDeducted;
  final double remainingPayable;
  final double newWalletBalance;
  final String status;
  final double? tiffinCharge;
  final String? areaName;
  final bool isComplementaryMeal;
  final String packagingType;

  const OrderResult({
    required this.orderId,
    required this.grandTotal,
    required this.walletDeducted,
    required this.remainingPayable,
    required this.newWalletBalance,
    required this.status,
    this.tiffinCharge,
    this.areaName,
    this.isComplementaryMeal = false,
    this.packagingType = 'tiffin',
  });

  factory OrderResult.fromJson(Map<String, dynamic> json) => OrderResult(
        orderId: int.parse(json['order_id'].toString()),
        grandTotal: double.parse(json['grand_total'].toString()),
        walletDeducted: double.parse(json['wallet_deducted'].toString()),
        remainingPayable: double.parse(json['remaining_payable'].toString()),
        newWalletBalance: double.parse(json['new_wallet_balance'].toString()),
        status: json['status'] as String? ?? 'PLACED',
        tiffinCharge: json['tiffin_charge'] != null ? double.tryParse(json['tiffin_charge'].toString()) : null,
        areaName: json['area_name'] as String?,
        isComplementaryMeal: json['is_complementary_meal'] == true,
        packagingType: json['packaging_type']?.toString() ?? 'tiffin',
      );
}

class OrderHistoryItem {
  final int orderId;
  final String hotelName;
  final String status;
  final String mealType;
  final double grandTotal;
  final double walletDeducted;
  final double? tiffinCharge;
  final int itemCount;
  final DateTime createdAt;
  final String tiffinReceivedToHotel;
  final String packagingType;

  const OrderHistoryItem({
    required this.orderId,
    required this.hotelName,
    required this.status,
    this.mealType = 'Lunch',
    required this.grandTotal,
    required this.walletDeducted,
    this.tiffinCharge,
    required this.itemCount,
    required this.createdAt,
    this.tiffinReceivedToHotel = 'pending',
    this.packagingType = 'tiffin',
  });

  factory OrderHistoryItem.fromJson(Map<String, dynamic> json) =>
      OrderHistoryItem(
        orderId: int.parse(json['order_id'].toString()),
        hotelName: json['hotel_name'] as String? ?? 'Unknown',
        status: json['status'] as String? ?? 'PLACED',
        mealType: json['meal_type']?.toString() ?? 'Lunch',
        grandTotal: double.parse(json['grand_total'].toString()),
        walletDeducted: double.parse(json['wallet_deducted'].toString()),
        tiffinCharge: json['tiffin_charge'] != null ? double.tryParse(json['tiffin_charge'].toString()) : null,
        itemCount: int.parse(json['item_count'].toString()),
        createdAt: DateTime.tryParse(json['created_at'] as String? ?? '') ??
            DateTime.now(),
        tiffinReceivedToHotel: json['tiffin_received_to_hotel'] as String? ?? 'pending',
        packagingType: json['packaging_type']?.toString() ?? 'tiffin',
      );
}

class OrderDetailsItem {
  final String foodName;
  final int quantity;
  final double price;
  final List<String> mandatoryItems;
  final List<String> selectedOptionalItems;

  const OrderDetailsItem({
    required this.foodName,
    required this.quantity,
    required this.price,
    this.mandatoryItems = const [],
    this.selectedOptionalItems = const [],
  });

  factory OrderDetailsItem.fromJson(Map<String, dynamic> json) =>
      OrderDetailsItem(
        foodName: json['food_name'] as String? ?? '',
        quantity: int.parse(json['quantity'].toString()),
        price: double.parse(json['price'].toString()),
        mandatoryItems: (json['mandatory_items'] as List? ?? []).map((e) => e.toString()).toList(),
        selectedOptionalItems: (json['selected_optional_items'] as List? ?? []).map((e) => e.toString()).toList(),
      );
}

class OrderDetailsHotel {
  final int id;
  final String hotelName;
  final String hotelAddress;
  final String phoneNumber;
  final String rating;
  final String photoUrl;
  final double latitude;
  final double longitude;

  const OrderDetailsHotel({
    required this.id,
    required this.hotelName,
    required this.hotelAddress,
    this.phoneNumber = '',
    required this.rating,
    required this.photoUrl,
    required this.latitude,
    required this.longitude,
  });

  factory OrderDetailsHotel.fromJson(Map<String, dynamic> json) =>
      OrderDetailsHotel(
        id: int.parse(json['id'].toString()),
        hotelName: json['hotel_name'] as String? ?? '',
        hotelAddress: json['hotel_address'] as String? ?? '',
        phoneNumber: json['phone_number']?.toString() ?? json['mobile_number']?.toString() ?? '',
        rating: json['rating'] as String? ?? '4.0',
        photoUrl: json['photo_url'] as String? ?? '',
        latitude: double.parse((json['latitude'] ?? 0.0).toString()),
        longitude: double.parse((json['longitude'] ?? 0.0).toString()),
      );
}

class OrderDetailsDeliveryPartner {
  final int id;
  final String name;
  final String rating;
  final String avatarUrl;
  String phoneNumber;
  final String vehicleNumber;
  double latitude;
  double longitude;

  OrderDetailsDeliveryPartner({
    required this.id,
    required this.name,
    required this.rating,
    required this.avatarUrl,
    required this.phoneNumber,
    required this.vehicleNumber,
    required this.latitude,
    required this.longitude,
  });

  factory OrderDetailsDeliveryPartner.fromJson(Map<String, dynamic> json) =>
      OrderDetailsDeliveryPartner(
        id: int.tryParse(json['id'].toString()) ?? 0,
        name: json['name'] as String? ?? '',
        rating: json['rating'] as String? ?? '4.0',
        avatarUrl: json['avatar_url'] as String? ?? '',
        phoneNumber: json['phone_number'] as String? ?? '',
        vehicleNumber: json['vehicle_number'] as String? ?? '',
        latitude: double.tryParse((json['latitude'] ?? 0.0).toString()) ?? 0.0,
        longitude: double.tryParse((json['longitude'] ?? 0.0).toString()) ?? 0.0,
      );
}

class OrderDetails {
  final int orderId;
  final String status;
  final String packagingType;
  final double subtotal;
  final double deliveryFee;
  final double taxAmount;
  final double grandTotal;
  final double walletDeducted;
  final double? tiffinCharge;
  final String paymentMethod;
  final String deliveryAddress;
  final String createdAt;
  final OrderDetailsHotel hotel;
  final List<OrderDetailsItem> items;
  final OrderDetailsDeliveryPartner? deliveryPartner;
  final double customerLatitude;
  final double customerLongitude;
  final String? deliveryOtp;
  final String? deliveredAt;

  const OrderDetails({
    required this.orderId,
    required this.status,
    this.packagingType = 'tiffin',
    required this.subtotal,
    required this.deliveryFee,
    required this.taxAmount,
    required this.grandTotal,
    required this.walletDeducted,
    this.tiffinCharge,
    required this.paymentMethod,
    required this.deliveryAddress,
    required this.createdAt,
    required this.hotel,
    required this.items,
    this.deliveryPartner,
    required this.customerLatitude,
    required this.customerLongitude,
    this.deliveryOtp,
    this.deliveredAt,
  });

  factory OrderDetails.fromJson(Map<String, dynamic> json) {
    final customer = json['customer'] as Map<String, dynamic>?;
    return OrderDetails(
      orderId: int.parse(json['order_id'].toString()),
      status: json['status'] as String? ?? 'created_order',
      packagingType: json['packaging_type']?.toString() ?? 'tiffin',
      subtotal: double.parse(json['subtotal'].toString()),
      deliveryFee: double.parse(json['delivery_fee'].toString()),
      taxAmount: double.parse(json['tax_amount'].toString()),
      grandTotal: double.parse(json['grand_total'].toString()),
      walletDeducted: double.parse(json['wallet_deducted'].toString()),
      tiffinCharge: json['tiffin_charge'] != null ? double.tryParse(json['tiffin_charge'].toString()) : null,
      paymentMethod: json['payment_method'] as String? ?? 'UPI',
      deliveryAddress: json['delivery_address'] as String? ?? '',
      createdAt: json['created_at'] as String? ?? '',
      hotel: OrderDetailsHotel.fromJson(json['hotel'] as Map<String, dynamic>),
      items: (json['items'] as List)
          .map((item) => OrderDetailsItem.fromJson(item as Map<String, dynamic>))
          .toList(),
      deliveryPartner: json['delivery_partner'] != null
          ? OrderDetailsDeliveryPartner.fromJson(json['delivery_partner'] as Map<String, dynamic>)
          : null,
      customerLatitude: double.parse((customer?['latitude'] ?? 18.5204).toString()),
      customerLongitude: double.parse((customer?['longitude'] ?? 73.8567).toString()),
      deliveryOtp: json['delivery_otp'] as String?,
      deliveredAt: json['delivered_at'] as String?,
    );
  }
}
