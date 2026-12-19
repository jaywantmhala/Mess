// lib/models/cart.dart

class CartItem {
  final int cartItemId;
  final int menuItemId;
  final String name;
  final double price;
  final int quantity;
  final double subtotal;
  final String? imageUrl;
  final String foodType; // 'VEG' or 'NON-VEG'

  const CartItem({
    required this.cartItemId,
    required this.menuItemId,
    required this.name,
    required this.price,
    required this.quantity,
    required this.subtotal,
    this.imageUrl,
    required this.foodType,
  });

  factory CartItem.fromJson(Map<String, dynamic> json) => CartItem(
        cartItemId: int.parse(json['cart_item_id'].toString()),
        menuItemId: int.parse(json['menu_item_id'].toString()),
        name: json['name'] as String? ?? 'Item',
        price: double.parse(json['price'].toString()),
        quantity: int.parse(json['quantity'].toString()),
        subtotal: double.parse(json['subtotal'].toString()),
        imageUrl: json['image_url'] as String?,
        foodType: json['food_type'] as String? ?? 'VEG',
      );

  bool get isVeg => foodType.toUpperCase() == 'VEG';
}

class CartHotel {
  final int id;
  final int? vendorId;
  final String name;

  const CartHotel({required this.id, this.vendorId, required this.name});

  factory CartHotel.fromJson(Map<String, dynamic> json) => CartHotel(
        id: int.parse(json['id'].toString()),
        vendorId: json['vendor_id'] != null ? int.tryParse(json['vendor_id'].toString()) : null,
        name: json['name'] as String? ?? 'Mess',
      );
}

class CartSummary {
  final List<CartItem> items;
  final CartHotel? hotel;
  final int totalQuantity;
  final double subtotal;
  final double originalSubtotal;
  final double deliveryFee;
  final double taxAmount;
  final double grandTotal;
  final double tiffinCharge;
  final double originalTiffinCharge;
  final double discountPercentage;
  final String? areaName;
  final bool isComplementaryMeal;
  final bool complementaryVendorMismatch;
  final int? lockedVendorId;
  final int? lockedHotelId;
  final String? lockedHotelName;

  bool get hasDiscount => originalTiffinCharge > tiffinCharge && originalTiffinCharge > 0;

  const CartSummary({
    required this.items,
    this.hotel,
    required this.totalQuantity,
    required this.subtotal,
    this.originalSubtotal = 0.0,
    required this.deliveryFee,
    required this.taxAmount,
    required this.grandTotal,
    this.tiffinCharge = 50.0,
    this.originalTiffinCharge = 0.0,
    this.discountPercentage = 0.0,
    this.areaName,
    this.isComplementaryMeal = false,
    this.complementaryVendorMismatch = false,
    this.lockedVendorId,
    this.lockedHotelId,
    this.lockedHotelName,
  });

  bool get isEmpty => items.isEmpty;

  factory CartSummary.fromJson(Map<String, dynamic> json) {
    final itemsList = (json['items'] as List? ?? [])
        .map((i) => CartItem.fromJson(i as Map<String, dynamic>))
        .toList();
    final isComp = json['is_complementary_meal'] == true;
    final parsedTiffin = double.tryParse((json['tiffin_charge'] ?? (isComp ? 0.0 : 50.0)).toString()) ?? 0.0;
    final parsedQty = int.tryParse((json['total_quantity'] ?? 0).toString()) ?? 0;
    final double tiffinVal;
    if (isComp) {
      tiffinVal = parsedQty <= 1 ? 0.0 : parsedTiffin;
    } else {
      tiffinVal = parsedTiffin > 0
          ? parsedTiffin
          : (50.0 * (parsedQty > 0 ? parsedQty : 1));
    }
    final origVal = double.tryParse((json['original_tiffin_charge'] ?? 0.0).toString()) ?? 0.0;
    final discPct = (origVal > tiffinVal && origVal > 0)
        ? (double.tryParse((json['discount_percentage'] ?? 0.0).toString()) ?? (((origVal - tiffinVal) / origVal) * 100))
        : 0.0;
    final parsedSubtotal = double.tryParse((json['subtotal'] ?? 0).toString()) ?? 0.0;
    final parsedOrigSubtotal = double.tryParse((json['original_subtotal'] ?? parsedSubtotal).toString()) ?? parsedSubtotal;

    return CartSummary(
      items: itemsList,
      hotel: json['hotel'] != null
          ? CartHotel.fromJson(json['hotel'] as Map<String, dynamic>)
          : null,
      totalQuantity: int.parse((json['total_quantity'] ?? 0).toString()),
      subtotal: parsedSubtotal,
      originalSubtotal: parsedOrigSubtotal,
      deliveryFee: double.parse((json['delivery_fee'] ?? 0).toString()),
      taxAmount: double.parse((json['tax_amount'] ?? 0).toString()),
      grandTotal: double.parse((json['grand_total'] ?? 0).toString()),
      tiffinCharge: tiffinVal,
      originalTiffinCharge: origVal,
      discountPercentage: discPct,
      areaName: json['area_name'] as String?,
      isComplementaryMeal: isComp,
      complementaryVendorMismatch: json['complementary_vendor_mismatch'] == true,
      lockedVendorId: json['locked_vendor_id'] != null ? int.tryParse(json['locked_vendor_id'].toString()) : null,
      lockedHotelId: json['locked_hotel_id'] != null ? int.tryParse(json['locked_hotel_id'].toString()) : null,
      lockedHotelName: json['locked_hotel_name'] as String?,
    );
  }

  static CartSummary empty() => const CartSummary(
        items: [],
        totalQuantity: 0,
        subtotal: 0,
        originalSubtotal: 0,
        deliveryFee: 0,
        taxAmount: 0,
        grandTotal: 0,
        tiffinCharge: 50.0,
        originalTiffinCharge: 0.0,
        discountPercentage: 0.0,
        areaName: null,
        isComplementaryMeal: false,
        complementaryVendorMismatch: false,
      );
}
