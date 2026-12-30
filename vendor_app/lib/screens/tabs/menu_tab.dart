// lib/screens/tabs/menu_tab.dart
import 'dart:io';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:image_picker/image_picker.dart';
import '../../models/hotel.dart';
import '../../models/menu_item.dart';
import '../../services/hotel_service.dart';
import '../../services/menu_service.dart';
import '../../services/cloudinary_service.dart';
import '../add_hotel_screen.dart';
import '../../widgets/custom_toast.dart';

class MenuTab extends StatefulWidget {
  const MenuTab({super.key});

  @override
  State<MenuTab> createState() => _MenuTabState();
}

class _MenuTabState extends State<MenuTab> {
  List<Hotel> _hotels = [];
  Hotel? _selectedHotel;
  List<MenuItem> _menuItems = [];
  List<MenuItem> _yesterdayItems = [];
  bool _isLoadingHotels = false;
  bool _isLoadingMenu = false;
  bool _isCopyingYesterday = false;
  String _sessionFilter = 'ALL'; // 'ALL' | 'Lunch' | 'Dinner'
  
  int _selectedDateIndex = 0;
  late String _selectedDate;
  
  final _picker = ImagePicker();

  @override
  void initState() {
    super.initState();
    _selectedDate = _formatDate(DateTime.now());
    _loadHotels();
  }

  Future<void> _loadHotels() async {
    setState(() => _isLoadingHotels = true);
    final hotels = await HotelService.instance.getHotels();
    setState(() {
      _hotels = hotels;
      if (_hotels.isNotEmpty) {
        _selectedHotel = _hotels.first;
      }
      _isLoadingHotels = false;
    });
    if (_selectedHotel != null) {
      _loadMenuItems();
    }
  }

  Future<void> _loadMenuItems() async {
    if (_selectedHotel == null) return;
    setState(() => _isLoadingMenu = true);
    final selectedDt = DateTime.tryParse(_selectedDate) ?? DateTime.now();
    final yesterdayStr = _formatDate(selectedDt.subtract(const Duration(days: 1)));

    final results = await Future.wait([
      MenuService.instance.getMenuItems(_selectedHotel!.id, _selectedDate),
      MenuService.instance.getMenuItems(_selectedHotel!.id, yesterdayStr),
    ]);
    if (!mounted) return;
    setState(() {
      _menuItems = results[0];
      _yesterdayItems = results[1];
      _isLoadingMenu = false;
    });
  }

  Future<void> _copyYesterdayMenu() async {
    if (_selectedHotel == null || _yesterdayItems.isEmpty || _isCopyingYesterday) return;
    setState(() => _isCopyingYesterday = true);

    final now = DateTime.now();
    final isToday = _selectedDate == _formatDate(now);
    int copied = 0;
    int skippedLunch = 0;

    for (final item in _yesterdayItems) {
      if (isToday && item.mealType.trim().toLowerCase() == 'lunch' && now.hour >= 16) {
        skippedLunch++;
        continue;
      }
      final res = await MenuService.instance.addMenuItem(
        hotelId: _selectedHotel!.id,
        foodName: item.foodName,
        description: item.description,
        foodType: item.foodType,
        price: item.price,
        spiceLevel: item.spiceLevel,
        isPopular: item.isPopular,
        isAvailable: true,
        menuDate: _selectedDate,
        mealType: item.mealType,
        imageUrl: item.imageUrl,
        mandatoryItems: item.mandatoryItems,
        optionalItems: item.optionalItems,
      );
      if (res.success) copied++;
    }

    if (!mounted) return;
    setState(() => _isCopyingYesterday = false);

    if (copied > 0) {
      SystemSound.play(SystemSoundType.alert);
      CustomToast.show(
        context,
        skippedLunch > 0
            ? 'Copied $copied item(s) (Lunch skipped after 4 PM)'
            : 'Copied $copied item(s) from yesterday!',
      );
      await _loadMenuItems();
    } else {
      CustomToast.show(
        context,
        skippedLunch > 0
            ? 'Lunch cutoff (4 PM) passed for today. Add Dinner instead.'
            : 'Could not copy yesterday\'s menu.',
        isError: true,
      );
    }
  }

  Future<void> _duplicateToOtherSession(MenuItem item, String targetMealType) async {
    if (_selectedHotel == null) return;
    final res = await MenuService.instance.addMenuItem(
      hotelId: _selectedHotel!.id,
      foodName: item.foodName,
      description: item.description,
      foodType: item.foodType,
      price: item.price,
      spiceLevel: item.spiceLevel,
      isPopular: item.isPopular,
      isAvailable: true,
      menuDate: _selectedDate,
      mealType: targetMealType,
      imageUrl: item.imageUrl,
      mandatoryItems: item.mandatoryItems,
      optionalItems: item.optionalItems,
    );
    if (!mounted) return;
    if (res.success) {
      CustomToast.show(context, 'Copied "${item.foodName}" to $targetMealType!');
      _loadMenuItems();
    } else {
      CustomToast.show(context, res.message, isError: true);
    }
  }

  String _formatDate(DateTime dt) {
    return "${dt.year}-${dt.month.toString().padLeft(2, '0')}-${dt.day.toString().padLeft(2, '0')}";
  }

  String _getDayName(int weekday) {
    switch (weekday) {
      case 1: return 'Mon';
      case 2: return 'Tue';
      case 3: return 'Wed';
      case 4: return 'Thu';
      case 5: return 'Fri';
      case 6: return 'Sat';
      case 7: return 'Sun';
      default: return '';
    }
  }

  bool _isMenuLocked(MenuItem item) {
    final now = DateTime.now();
    final todayStr = _formatDate(now);
    final cmp = item.menuDate.compareTo(todayStr);
    if (cmp < 0) {
      return true; // Past dates are locked
    }
    if (cmp > 0) {
      return false; // Future dates are editable
    }
    // Today's date
    if (item.mealType.trim().toLowerCase() == 'lunch') {
      return now.hour >= 16; // Lunch closed at 4:00 PM
    }
    return false; // Dinner active until midnight
  }

  Widget _buildMealTypeBadge(String mealType, {bool isLocked = false}) {
    final isLunch = mealType.trim().toLowerCase() == 'lunch';
    final bgColor = isLunch ? const Color(0xFFFFF7ED) : const Color(0xFFF5F3FF);
    final borderColor = isLunch ? const Color(0xFFFFEDD5) : const Color(0xFFEDE9FE);
    final textColor = isLunch ? const Color(0xFFC2410C) : const Color(0xFF6D28D9);
    final icon = isLunch ? Icons.wb_sunny_rounded : Icons.nightlight_round;
    final label = isLunch ? 'Lunch' : 'Dinner';

    return Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        Container(
          padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
          decoration: BoxDecoration(
            color: bgColor,
            borderRadius: BorderRadius.circular(6),
            border: Border.all(color: borderColor),
          ),
          child: Row(
            mainAxisSize: MainAxisSize.min,
            children: [
              Icon(icon, size: 12, color: textColor),
              const SizedBox(width: 4),
              Text(
                label,
                style: TextStyle(
                  fontSize: 11,
                  fontWeight: FontWeight.w700,
                  color: textColor,
                ),
              ),
            ],
          ),
        ),
        if (isLocked) ...[
          const SizedBox(width: 6),
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 3),
            decoration: BoxDecoration(
              color: const Color(0xFFF1F5F9),
              borderRadius: BorderRadius.circular(6),
              border: Border.all(color: const Color(0xFFE2E8F0)),
            ),
            child: const Row(
              mainAxisSize: MainAxisSize.min,
              children: [
                Icon(Icons.lock_rounded, size: 11, color: Color(0xFF64748B)),
                SizedBox(width: 3),
                Text(
                  'Locked',
                  style: TextStyle(
                    fontSize: 10,
                    fontWeight: FontWeight.w600,
                    color: Color(0xFF64748B),
                  ),
                ),
              ],
            ),
          ),
        ],
      ],
    );
  }

  void _showAddOrEditFoodDialog({MenuItem? existingItem}) {
    if (existingItem != null && _isMenuLocked(existingItem)) {
      CustomToast.show(
        context,
        'This ${existingItem.mealType} menu cannot be edited because its meal time has passed.',
        isError: true,
      );
      return;
    }

    final formKey = GlobalKey<FormState>();
    final nameController = TextEditingController(text: existingItem?.foodName);
    final descController = TextEditingController(text: existingItem?.description);
    final customMandatoryController = TextEditingController();
    String selectedType = existingItem?.foodType ?? 'VEG';
    String selectedSpice = existingItem?.spiceLevel ?? 'NONE';
    String selectedMealType = existingItem?.mealType ?? (DateTime.now().hour < 16 ? 'Lunch' : 'Dinner');
    bool isPopular = existingItem?.isPopular ?? false;
    bool isAvailable = existingItem?.isAvailable ?? true;

    final List<String> mandatoryItems = existingItem != null
        ? List<String>.from(existingItem.mandatoryItems.where((e) => e.trim().isNotEmpty))
        : ['4 Roti', 'Dal', 'Rice'];

    final List<TextEditingController> drySabjiControllers = [];
    final List<TextEditingController> gravySabjiControllers = [];

    if (existingItem != null && existingItem.optionalItems.isNotEmpty) {
      for (var s in existingItem.optionalItems) {
        if (s.startsWith('Sukhi Bhaji: ') || s.startsWith('Dry Sabji: ')) {
          drySabjiControllers.add(TextEditingController(text: s.replaceFirst(RegExp(r'^(Sukhi Bhaji|Dry Sabji):\s*'), '')));
        } else if (s.startsWith('Patal Bhaji: ') || s.startsWith('Gravy Sabji: ')) {
          gravySabjiControllers.add(TextEditingController(text: s.replaceFirst(RegExp(r'^(Patal Bhaji|Gravy Sabji):\s*'), '')));
        } else if (drySabjiControllers.length < 2) {
          drySabjiControllers.add(TextEditingController(text: s));
        } else {
          gravySabjiControllers.add(TextEditingController(text: s));
        }
      }
    }
    while (drySabjiControllers.length < 2) {
      drySabjiControllers.add(TextEditingController());
    }
    while (gravySabjiControllers.length < 2) {
      gravySabjiControllers.add(TextEditingController());
    }

    const thaliPresets = [
      {'label': 'Special Veg Thali', 'type': 'VEG', 'items': ['4 Roti', 'Dal', 'Jeera Rice', 'Salad']},
      {'label': 'Regular Meal', 'type': 'VEG', 'items': ['4 Roti', 'Dal', 'Rice']},
      {'label': 'Mini Tiffin', 'type': 'VEG', 'items': ['3 Chapati', 'Rice']},
      {'label': 'Special Non-Veg Thali', 'type': 'NON-VEG', 'items': ['4 Roti', 'Rice', 'Salad']},
    ];
    const quickMandatoryChips = [
      '4 Roti', '3 Chapati', '2 Bhakri', 'Dal', 'Rice', 'Jeera Rice', 'Salad', 'Papad', 'Buttermilk', 'Sweet',
    ];
    const quickSabjiChips = [
      'Paneer Masala', 'Aloo Gobi', 'Bhindi Fry', 'Matar Paneer', 'Mix Veg', 'Dal Tadka', 'Chole', 'Baingan Masala',
    ];

    File? pickedImage;
    String? currentImageUrl = existingItem?.imageUrl;
    bool isSaving = false;

    showModalBottomSheet(
      context: context,
      isScrollControlled: true,
      backgroundColor: Colors.white,
      shape: const RoundedRectangleBorder(
        borderRadius: BorderRadius.vertical(top: Radius.circular(24)),
      ),
      builder: (context) {
        return StatefulBuilder(
          builder: (context, setModalState) {
            void fillSabjiSuggestion(String sabji) {
              for (final c in drySabjiControllers) {
                if (c.text.trim() == sabji) return;
              }
              for (final c in gravySabjiControllers) {
                if (c.text.trim() == sabji) return;
              }
              for (final c in drySabjiControllers) {
                if (c.text.trim().isEmpty) {
                  setModalState(() => c.text = sabji);
                  return;
                }
              }
              for (final c in gravySabjiControllers) {
                if (c.text.trim().isEmpty) {
                  setModalState(() => c.text = sabji);
                  return;
                }
              }
            }

            return ConstrainedBox(
              constraints: BoxConstraints(
                maxHeight: MediaQuery.of(context).size.height * 0.90,
              ),
              child: Padding(
                padding: EdgeInsets.only(
                  bottom: MediaQuery.of(context).viewInsets.bottom,
                ),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Padding(
                      padding: const EdgeInsets.fromLTRB(20, 12, 12, 8),
                      child: Column(
                        children: [
                          Container(
                            width: 40,
                            height: 4,
                            decoration: BoxDecoration(color: Colors.grey[300], borderRadius: BorderRadius.circular(2)),
                          ),
                          const SizedBox(height: 12),
                          Row(
                            children: [
                              Expanded(
                                child: Text(
                                  existingItem != null ? 'Edit Menu Item' : 'Quick Add Menu',
                                  style: const TextStyle(fontSize: 19, fontWeight: FontWeight.w800, color: Color(0xFF1E293B)),
                                ),
                              ),
                              IconButton(
                                icon: const Icon(Icons.close_rounded, color: Color(0xFF64748B)),
                                onPressed: () => Navigator.pop(context),
                              ),
                            ],
                          ),
                        ],
                      ),
                    ),
                    const Divider(height: 1, color: Color(0xFFE2E8F0)),

                    Flexible(
                      child: SingleChildScrollView(
                        padding: const EdgeInsets.fromLTRB(20, 16, 20, 16),
                        child: Form(
                          key: formKey,
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Row(
                                children: [
                                  Expanded(
                                    child: GestureDetector(
                                      onTap: existingItem == null ? () => setModalState(() => selectedMealType = 'Lunch') : null,
                                      child: Container(
                                        padding: const EdgeInsets.symmetric(vertical: 10),
                                        decoration: BoxDecoration(
                                          color: selectedMealType == 'Lunch' ? const Color(0xFFFFF7ED) : const Color(0xFFF8FAFC),
                                          borderRadius: BorderRadius.circular(10),
                                          border: Border.all(
                                            color: selectedMealType == 'Lunch' ? const Color(0xFFEA580C) : const Color(0xFFE2E8F0),
                                            width: selectedMealType == 'Lunch' ? 1.6 : 1,
                                          ),
                                        ),
                                        child: Center(
                                          child: Text(
                                            '🍛 Lunch',
                                            style: TextStyle(
                                              fontSize: 13,
                                              fontWeight: FontWeight.w700,
                                              color: selectedMealType == 'Lunch' ? const Color(0xFFEA580C) : const Color(0xFF64748B),
                                            ),
                                          ),
                                        ),
                                      ),
                                    ),
                                  ),
                                  const SizedBox(width: 8),
                                  Expanded(
                                    child: GestureDetector(
                                      onTap: existingItem == null ? () => setModalState(() => selectedMealType = 'Dinner') : null,
                                      child: Container(
                                        padding: const EdgeInsets.symmetric(vertical: 10),
                                        decoration: BoxDecoration(
                                          color: selectedMealType == 'Dinner' ? const Color(0xFFEEF2FF) : const Color(0xFFF8FAFC),
                                          borderRadius: BorderRadius.circular(10),
                                          border: Border.all(
                                            color: selectedMealType == 'Dinner' ? const Color(0xFF4F46E5) : const Color(0xFFE2E8F0),
                                            width: selectedMealType == 'Dinner' ? 1.6 : 1,
                                          ),
                                        ),
                                        child: Center(
                                          child: Text(
                                            '🌙 Dinner',
                                            style: TextStyle(
                                              fontSize: 13,
                                              fontWeight: FontWeight.w700,
                                              color: selectedMealType == 'Dinner' ? const Color(0xFF4F46E5) : const Color(0xFF64748B),
                                            ),
                                          ),
                                        ),
                                      ),
                                    ),
                                  ),
                                  const SizedBox(width: 10),
                                  GestureDetector(
                                    onTap: () => setModalState(() => selectedType = selectedType == 'VEG' ? 'NON-VEG' : 'VEG'),
                                    child: Container(
                                      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
                                      decoration: BoxDecoration(
                                        color: selectedType == 'VEG' ? const Color(0xFFF0FDF4) : const Color(0xFFFEF2F2),
                                        borderRadius: BorderRadius.circular(10),
                                        border: Border.all(
                                          color: selectedType == 'VEG' ? const Color(0xFF16A34A) : const Color(0xFFDC2626),
                                          width: 1.5,
                                        ),
                                      ),
                                      child: Text(
                                        selectedType == 'VEG' ? '🟢 Veg' : '🔴 Non-Veg',
                                        style: TextStyle(
                                          fontSize: 12.5,
                                          fontWeight: FontWeight.w800,
                                          color: selectedType == 'VEG' ? const Color(0xFF15803D) : const Color(0xFFB91C1C),
                                        ),
                                      ),
                                    ),
                                  ),
                                ],
                              ),
                              const SizedBox(height: 16),

                              const Text('Thali / Dish Name *', style: TextStyle(fontSize: 13.5, fontWeight: FontWeight.w700, color: Color(0xFF1E293B))),
                              const SizedBox(height: 6),
                              TextFormField(
                                controller: nameController,
                                textCapitalization: TextCapitalization.words,
                                decoration: InputDecoration(
                                  hintText: 'e.g. Special Veg Thali',
                                  hintStyle: const TextStyle(color: Color(0xFF94A3B8), fontSize: 13.5),
                                  contentPadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
                                  border: OutlineInputBorder(borderRadius: BorderRadius.circular(12)),
                                ),
                                validator: (v) => v == null || v.trim().isEmpty ? 'Dish name is required' : null,
                              ),
                              if (existingItem == null) ...[
                                const SizedBox(height: 8),
                                SingleChildScrollView(
                                  scrollDirection: Axis.horizontal,
                                  child: Row(
                                    children: thaliPresets.map((preset) {
                                      final label = preset['label'] as String;
                                      return Padding(
                                        padding: const EdgeInsets.only(right: 6),
                                        child: ActionChip(
                                          label: Text(label, style: const TextStyle(fontSize: 11.5, fontWeight: FontWeight.w600)),
                                          backgroundColor: const Color(0xFFF8FAFC),
                                          side: const BorderSide(color: Color(0xFFE2E8F0)),
                                          onPressed: () {
                                            setModalState(() {
                                              nameController.text = label;
                                              selectedType = preset['type'] as String;
                                              mandatoryItems
                                                ..clear()
                                                ..addAll(List<String>.from(preset['items'] as List));
                                            });
                                          },
                                        ),
                                      );
                                    }).toList(),
                                  ),
                                ),
                              ],
                              const SizedBox(height: 16),

                              Container(
                                padding: const EdgeInsets.all(12),
                                decoration: BoxDecoration(
                                  color: const Color(0xFFFFF8F8),
                                  borderRadius: BorderRadius.circular(14),
                                  border: Border.all(color: const Color(0xFFFECACA)),
                                ),
                                child: Column(
                                  crossAxisAlignment: CrossAxisAlignment.start,
                                  children: [
                                    const Text(
                                      'Included in Thali (Tap to Add / Remove)',
                                      style: TextStyle(fontSize: 13.5, fontWeight: FontWeight.w800, color: Color(0xFFDC2626)),
                                    ),
                                    const SizedBox(height: 8),
                                    Wrap(
                                      spacing: 6,
                                      runSpacing: 6,
                                      children: quickMandatoryChips.map((chip) {
                                        final isSelected = mandatoryItems.any((e) => e.toLowerCase() == chip.toLowerCase());
                                        return FilterChip(
                                          label: Text(
                                            chip,
                                            style: TextStyle(
                                              fontSize: 12,
                                              fontWeight: FontWeight.w600,
                                              color: isSelected ? Colors.white : const Color(0xFF334155),
                                            ),
                                          ),
                                          selected: isSelected,
                                          selectedColor: const Color(0xFFE23744),
                                          checkmarkColor: Colors.white,
                                          backgroundColor: Colors.white,
                                          side: BorderSide(color: isSelected ? const Color(0xFFE23744) : const Color(0xFFE2E8F0)),
                                          onSelected: (val) {
                                            setModalState(() {
                                              if (val) {
                                                mandatoryItems.add(chip);
                                              } else {
                                                mandatoryItems.removeWhere((e) => e.toLowerCase() == chip.toLowerCase());
                                              }
                                            });
                                          },
                                        );
                                      }).toList(),
                                    ),
                                    if (mandatoryItems.any((e) => !quickMandatoryChips.any((q) => q.toLowerCase() == e.toLowerCase()))) ...[
                                      const SizedBox(height: 8),
                                      Wrap(
                                        spacing: 6,
                                        runSpacing: 6,
                                        children: mandatoryItems
                                            .where((e) => !quickMandatoryChips.any((q) => q.toLowerCase() == e.toLowerCase()))
                                            .map((custom) => Chip(
                                                  label: Text(custom, style: const TextStyle(fontSize: 12, fontWeight: FontWeight.w600)),
                                                  backgroundColor: Colors.white,
                                                  deleteIconColor: Colors.redAccent,
                                                  onDeleted: () => setModalState(() => mandatoryItems.remove(custom)),
                                                ))
                                            .toList(),
                                      ),
                                    ],
                                    const SizedBox(height: 10),
                                    Row(
                                      children: [
                                        Expanded(
                                          child: TextField(
                                            controller: customMandatoryController,
                                            textCapitalization: TextCapitalization.words,
                                            decoration: InputDecoration(
                                              hintText: 'Add custom item (e.g. 2 Gulab Jamun)',
                                              hintStyle: const TextStyle(fontSize: 12.5, color: Color(0xFF94A3B8)),
                                              isDense: true,
                                              filled: true,
                                              fillColor: Colors.white,
                                              contentPadding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
                                              border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                                            ),
                                          ),
                                        ),
                                        const SizedBox(width: 8),
                                        ElevatedButton(
                                          onPressed: () {
                                            final txt = customMandatoryController.text.trim();
                                            if (txt.isEmpty) return;
                                            setModalState(() {
                                              if (!mandatoryItems.any((e) => e.toLowerCase() == txt.toLowerCase())) {
                                                mandatoryItems.add(txt);
                                              }
                                              customMandatoryController.clear();
                                            });
                                          },
                                          style: ElevatedButton.styleFrom(
                                            backgroundColor: const Color(0xFFE23744),
                                            foregroundColor: Colors.white,
                                            padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 11),
                                            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
                                          ),
                                          child: const Text('Add', style: TextStyle(fontWeight: FontWeight.bold)),
                                        ),
                                      ],
                                    ),
                                  ],
                                ),
                              ),
                              const SizedBox(height: 16),

                              Container(
                                padding: const EdgeInsets.all(12),
                                decoration: BoxDecoration(
                                  color: const Color(0xFFF0F7FF),
                                  borderRadius: BorderRadius.circular(14),
                                  border: Border.all(color: const Color(0xFFBFDBFE)),
                                ),
                                child: Column(
                                  crossAxisAlignment: CrossAxisAlignment.start,
                                  children: [
                                    const Text(
                                      "Today's Sabji Options (Optional Choices)",
                                      style: TextStyle(fontSize: 13.5, fontWeight: FontWeight.w800, color: Color(0xFF1D4ED8)),
                                    ),
                                    const SizedBox(height: 8),
                                    SingleChildScrollView(
                                      scrollDirection: Axis.horizontal,
                                      child: Row(
                                        children: quickSabjiChips.map((sabji) {
                                          return Padding(
                                            padding: const EdgeInsets.only(right: 6),
                                            child: ActionChip(
                                              label: Text('+ $sabji', style: const TextStyle(fontSize: 11.5, fontWeight: FontWeight.w600, color: Color(0xFF1E40AF))),
                                              backgroundColor: Colors.white,
                                              side: const BorderSide(color: Color(0xFFBFDBFE)),
                                              onPressed: () => fillSabjiSuggestion(sabji),
                                            ),
                                          );
                                        }).toList(),
                                      ),
                                    ),
                                    const SizedBox(height: 10),
                                    Row(
                                      children: [
                                        Expanded(
                                          child: TextField(
                                            controller: drySabjiControllers[0],
                                            textCapitalization: TextCapitalization.words,
                                            decoration: InputDecoration(
                                              labelText: 'Sukhi Bhaji 1',
                                              hintText: 'e.g. Bhindi Fry',
                                              isDense: true,
                                              filled: true,
                                              fillColor: Colors.white,
                                              border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                                            ),
                                          ),
                                        ),
                                        const SizedBox(width: 8),
                                        Expanded(
                                          child: TextField(
                                            controller: drySabjiControllers[1],
                                            textCapitalization: TextCapitalization.words,
                                            decoration: InputDecoration(
                                              labelText: 'Sukhi Bhaji 2',
                                              hintText: 'e.g. Jeera Aloo',
                                              isDense: true,
                                              filled: true,
                                              fillColor: Colors.white,
                                              border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                                            ),
                                          ),
                                        ),
                                      ],
                                    ),
                                    const SizedBox(height: 8),
                                    Row(
                                      children: [
                                        Expanded(
                                          child: TextField(
                                            controller: gravySabjiControllers[0],
                                            textCapitalization: TextCapitalization.words,
                                            decoration: InputDecoration(
                                              labelText: 'Patal Bhaji 1',
                                              hintText: 'e.g. Paneer Masala',
                                              isDense: true,
                                              filled: true,
                                              fillColor: Colors.white,
                                              border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                                            ),
                                          ),
                                        ),
                                        const SizedBox(width: 8),
                                        Expanded(
                                          child: TextField(
                                            controller: gravySabjiControllers[1],
                                            textCapitalization: TextCapitalization.words,
                                            decoration: InputDecoration(
                                              labelText: 'Patal Bhaji 2',
                                              hintText: 'e.g. Dal Tadka',
                                              isDense: true,
                                              filled: true,
                                              fillColor: Colors.white,
                                              border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                                            ),
                                          ),
                                        ),
                                      ],
                                    ),
                                  ],
                                ),
                              ),
                              const SizedBox(height: 12),

                              Container(
                                decoration: BoxDecoration(
                                  color: const Color(0xFFF8FAFC),
                                  borderRadius: BorderRadius.circular(12),
                                  border: Border.all(color: const Color(0xFFE2E8F0)),
                                ),
                                child: Theme(
                                  data: Theme.of(context).copyWith(dividerColor: Colors.transparent),
                                  child: ExpansionTile(
                                    initiallyExpanded: existingItem != null,
                                    tilePadding: const EdgeInsets.symmetric(horizontal: 14),
                                    childrenPadding: const EdgeInsets.fromLTRB(14, 0, 14, 14),
                                    title: const Text(
                                      'More Options (Photo, Spice & Details)',
                                      style: TextStyle(fontSize: 13.5, fontWeight: FontWeight.w700, color: Color(0xFF334155)),
                                    ),
                                    children: [
                                      Row(
                                        children: [
                                          GestureDetector(
                                            onTap: () async {
                                              final picked = await _picker.pickImage(source: ImageSource.gallery, imageQuality: 80);
                                              if (picked != null) {
                                                setModalState(() => pickedImage = File(picked.path));
                                              }
                                            },
                                            child: Container(
                                              width: 76,
                                              height: 76,
                                              decoration: BoxDecoration(
                                                color: Colors.white,
                                                borderRadius: BorderRadius.circular(12),
                                                border: Border.all(color: const Color(0xFFCBD5E1)),
                                              ),
                                              child: pickedImage != null
                                                  ? ClipRRect(borderRadius: BorderRadius.circular(12), child: Image.file(pickedImage!, fit: BoxFit.cover))
                                                  : (currentImageUrl != null
                                                      ? ClipRRect(borderRadius: BorderRadius.circular(12), child: Image.network(currentImageUrl, fit: BoxFit.cover))
                                                      : const Column(
                                                          mainAxisAlignment: MainAxisAlignment.center,
                                                          children: [
                                                            Icon(Icons.add_a_photo_rounded, color: Color(0xFF94A3B8), size: 22),
                                                            SizedBox(height: 2),
                                                            Text('Photo', style: TextStyle(color: Color(0xFF94A3B8), fontSize: 11)),
                                                          ],
                                                        )),
                                            ),
                                          ),
                                          const SizedBox(width: 12),
                                          Expanded(
                                            child: DropdownButtonFormField<String>(
                                              initialValue: selectedSpice,
                                              decoration: InputDecoration(
                                                labelText: 'Spice Level',
                                                filled: true,
                                                fillColor: Colors.white,
                                                contentPadding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
                                                border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                                              ),
                                              items: const [
                                                DropdownMenuItem(value: 'NONE', child: Text('Normal / None')),
                                                DropdownMenuItem(value: 'LOW', child: Text('Low Spice')),
                                                DropdownMenuItem(value: 'MEDIUM', child: Text('Medium Spice')),
                                                DropdownMenuItem(value: 'HIGH', child: Text('Spicy')),
                                              ],
                                              onChanged: (val) {
                                                if (val != null) selectedSpice = val;
                                              },
                                            ),
                                          ),
                                        ],
                                      ),
                                      const SizedBox(height: 10),
                                      TextFormField(
                                        controller: descController,
                                        maxLines: 2,
                                        decoration: InputDecoration(
                                          labelText: 'Short Note / Description (Optional)',
                                          filled: true,
                                          fillColor: Colors.white,
                                          contentPadding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
                                          border: OutlineInputBorder(borderRadius: BorderRadius.circular(10)),
                                        ),
                                      ),
                                      SwitchListTile(
                                        title: const Text('Mark as Popular', style: TextStyle(fontSize: 13.5, fontWeight: FontWeight.w700)),
                                        value: isPopular,
                                        activeThumbColor: const Color(0xFFF07070),
                                        contentPadding: EdgeInsets.zero,
                                        dense: true,
                                        onChanged: (val) => setModalState(() => isPopular = val),
                                      ),
                                      SwitchListTile(
                                        title: const Text('Item Available Today', style: TextStyle(fontSize: 13.5, fontWeight: FontWeight.w700)),
                                        value: isAvailable,
                                        activeThumbColor: const Color(0xFF2563EB),
                                        contentPadding: EdgeInsets.zero,
                                        dense: true,
                                        onChanged: (val) => setModalState(() => isAvailable = val),
                                      ),
                                    ],
                                  ),
                                ),
                              ),
                            ],
                          ),
                        ),
                      ),
                    ),

                    Container(
                      padding: const EdgeInsets.fromLTRB(20, 12, 20, 20),
                      decoration: const BoxDecoration(
                        color: Colors.white,
                        border: Border(top: BorderSide(color: Color(0xFFE2E8F0))),
                      ),
                      child: SizedBox(
                        width: double.infinity,
                        height: 50,
                        child: ElevatedButton(
                          onPressed: isSaving
                              ? null
                              : () async {
                                  if (!formKey.currentState!.validate()) return;
                                  setModalState(() => isSaving = true);

                                  String? uploadedUrl = currentImageUrl;
                                  if (pickedImage != null) {
                                    uploadedUrl = await CloudinaryService.uploadImage(pickedImage!);
                                  }

                                  final mandatoryList = mandatoryItems
                                      .map((s) => s.trim())
                                      .where((s) => s.isNotEmpty)
                                      .toList();

                                  final List<String> optionalList = [];
                                  for (var c in drySabjiControllers) {
                                    final t = c.text.trim();
                                    if (t.isNotEmpty) optionalList.add('Sukhi Bhaji: $t');
                                  }
                                  for (var c in gravySabjiControllers) {
                                    final t = c.text.trim();
                                    if (t.isNotEmpty) optionalList.add('Patal Bhaji: $t');
                                  }

                                  final MenuResult res;
                                  if (existingItem != null) {
                                    res = await MenuService.instance.editMenuItem(
                                      id: existingItem.id,
                                      foodName: nameController.text,
                                      description: descController.text,
                                      foodType: selectedType,
                                      price: 0,
                                      spiceLevel: selectedSpice,
                                      isPopular: isPopular,
                                      isAvailable: isAvailable,
                                      menuDate: _selectedDate,
                                      mealType: existingItem.mealType,
                                      imageUrl: uploadedUrl,
                                      mandatoryItems: mandatoryList,
                                      optionalItems: optionalList,
                                    );
                                  } else {
                                    res = await MenuService.instance.addMenuItem(
                                      hotelId: _selectedHotel!.id,
                                      foodName: nameController.text,
                                      description: descController.text,
                                      foodType: selectedType,
                                      price: 0,
                                      spiceLevel: selectedSpice,
                                      isPopular: isPopular,
                                      isAvailable: isAvailable,
                                      menuDate: _selectedDate,
                                      mealType: selectedMealType,
                                      imageUrl: uploadedUrl,
                                      mandatoryItems: mandatoryList,
                                      optionalItems: optionalList,
                                    );
                                  }

                                  if (res.success) {
                                    SystemSound.play(SystemSoundType.alert);
                                    if (context.mounted) {
                                      Navigator.pop(context);
                                      CustomToast.show(context, res.message);
                                    }
                                    _loadMenuItems();
                                  } else {
                                    setModalState(() => isSaving = false);
                                    if (context.mounted) {
                                      CustomToast.show(context, res.message, isError: true);
                                    }
                                  }
                                },
                          style: ElevatedButton.styleFrom(
                            backgroundColor: const Color(0xFFE23744),
                            foregroundColor: Colors.white,
                            shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                          ),
                          child: isSaving
                              ? const SizedBox(width: 24, height: 24, child: CircularProgressIndicator(color: Colors.white, strokeWidth: 2))
                              : Text(
                                  existingItem != null ? 'Save Changes' : 'Save Menu Item',
                                  style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w800),
                                ),
                        ),
                      ),
                    ),
                  ],
                ),
              ),
            );
          },
        );
      },
    );
  }

  Future<void> _toggleAvailability(MenuItem item) async {
    if (_isMenuLocked(item)) {
      if (mounted) {
        CustomToast.show(
          context,
          'This ${item.mealType} menu is locked because its meal time has passed.',
          isError: true,
        );
      }
      return;
    }
    final newAvailability = !item.isAvailable;
    final res = await MenuService.instance.editMenuItem(
      id: item.id,
      foodName: item.foodName,
      description: item.description,
      foodType: item.foodType,
      price: 0,
      spiceLevel: item.spiceLevel,
      isPopular: item.isPopular,
      isAvailable: newAvailability,
      mandatoryItems: item.mandatoryItems,
      optionalItems: item.optionalItems,
      menuDate: item.menuDate,
      imageUrl: item.imageUrl,
    );
    if (res.success) {
      _loadMenuItems();
      if (mounted) {
        CustomToast.show(
          context,
          newAvailability ? '"${item.foodName}" is now Available' : '"${item.foodName}" marked as Ended',
          isError: !newAvailability,
        );
      }
    } else {
      if (mounted) {
        CustomToast.show(context, res.message, isError: true);
      }
    }
  }

  void _confirmDeleteMenuItem(MenuItem item) {
    showDialog(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('Remove Food Item?', style: TextStyle(fontWeight: FontWeight.bold)),
        content: Text('Are you sure you want to remove "${item.foodName}" from the daily menu?'),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context),
            child: const Text('Cancel', style: TextStyle(color: Colors.grey)),
          ),
          TextButton(
            onPressed: () async {
              Navigator.pop(context);
              final res = await MenuService.instance.deleteMenuItem(item.id);
              if (res.success) {
                if (context.mounted) {
                  CustomToast.show(context, res.message);
                }
                _loadMenuItems();
              } else {
                if (context.mounted) {
                  showDialog(
                    context: context,
                    builder: (context) => AlertDialog(
                      title: const Text('Error'),
                      content: Text(res.message),
                      actions: [
                        TextButton(onPressed: () => Navigator.pop(context), child: const Text('OK')),
                      ],
                    ),
                  );
                }
              }
            },
            child: const Text('Remove', style: TextStyle(color: Colors.redAccent, fontWeight: FontWeight.bold)),
          ),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      backgroundColor: const Color(0xFFF9FBFC),
      appBar: AppBar(
        title: const Text('Daily Food Menu', style: TextStyle(fontWeight: FontWeight.bold, color: Color(0xFF1E293B))),
        backgroundColor: Colors.white,
        elevation: 0.5,
      ),
      body: _isLoadingHotels
          ? const Center(child: CircularProgressIndicator())
          : _hotels.isEmpty
              ? _buildNoHotelsState()
              : Center(
                  child: ConstrainedBox(
                    constraints: const BoxConstraints(maxWidth: 640),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                    // Hotel Selector Dropdown
                    Container(
                      color: Colors.white,
                      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
                      child: Row(
                        children: [
                          const Icon(Icons.storefront_rounded, color: Color(0xFFF07070)),
                          const SizedBox(width: 10),
                          Expanded(
                            child: DropdownButtonHideUnderline(
                              child: DropdownButton<Hotel>(
                                value: _selectedHotel,
                                isExpanded: true,
                                icon: const Icon(Icons.keyboard_arrow_down_rounded, color: Color(0xFF94A3B8)),
                                items: _hotels.map((h) {
                                  return DropdownMenuItem(
                                    value: h,
                                    child: Text(
                                      h.hotelName,
                                      style: const TextStyle(fontWeight: FontWeight.bold, fontSize: 16, color: Color(0xFF1E293B)),
                                    ),
                                  );
                                }).toList(),
                                onChanged: (Hotel? val) {
                                  if (val != null) {
                                    setState(() {
                                      _selectedHotel = val;
                                    });
                                    _loadMenuItems();
                                  }
                                },
                              ),
                            ),
                          ),
                        ],
                      ),
                    ),
                    
                    // Horizontal Date Slider
                    Container(
                      color: Colors.white,
                      padding: const EdgeInsets.fromLTRB(16, 4, 16, 16),
                      child: _buildDateSlider(),
                    ),
                    
                    const SizedBox(height: 8),

                    // Quick Actions: Add Thali + Repeat Yesterday + Session Filter
                    if (_selectedHotel != null) ...[
                      Padding(
                        padding: const EdgeInsets.symmetric(horizontal: 16.0, vertical: 6.0),
                        child: Row(
                          children: [
                            Expanded(
                              child: ElevatedButton.icon(
                                onPressed: () => _showAddOrEditFoodDialog(),
                                icon: const Icon(Icons.add_circle_outline_rounded, size: 20),
                                label: const Text('Quick Add Menu', style: TextStyle(fontWeight: FontWeight.w800, fontSize: 14)),
                                style: ElevatedButton.styleFrom(
                                  backgroundColor: const Color(0xFFE23744),
                                  foregroundColor: Colors.white,
                                  padding: const EdgeInsets.symmetric(vertical: 13),
                                  shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                                  elevation: 0,
                                ),
                              ),
                            ),
                            if (_yesterdayItems.isNotEmpty) ...[
                              const SizedBox(width: 10),
                              Expanded(
                                child: OutlinedButton.icon(
                                  onPressed: _isCopyingYesterday ? null : _copyYesterdayMenu,
                                  icon: _isCopyingYesterday
                                      ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2))
                                      : const Icon(Icons.content_copy_rounded, size: 18),
                                  label: Text(
                                    'Repeat Yesterday (${_yesterdayItems.length})',
                                    style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 13),
                                    overflow: TextOverflow.ellipsis,
                                  ),
                                  style: OutlinedButton.styleFrom(
                                    foregroundColor: const Color(0xFF0F172A),
                                    backgroundColor: Colors.white,
                                    side: const BorderSide(color: Color(0xFFCBD5E1)),
                                    padding: const EdgeInsets.symmetric(vertical: 13, horizontal: 10),
                                    shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(14)),
                                  ),
                                ),
                              ),
                            ],
                          ],
                        ),
                      ),
                      Padding(
                        padding: const EdgeInsets.fromLTRB(16, 2, 16, 6),
                        child: Row(
                          children: [
                            _buildSessionFilterChip('ALL', 'All (${_menuItems.length})'),
                            const SizedBox(width: 8),
                            _buildSessionFilterChip(
                              'Lunch',
                              '🍛 Lunch (${_menuItems.where((m) => m.mealType.toLowerCase() == 'lunch').length})',
                            ),
                            const SizedBox(width: 8),
                            _buildSessionFilterChip(
                              'Dinner',
                              '🌙 Dinner (${_menuItems.where((m) => m.mealType.toLowerCase() == 'dinner').length})',
                            ),
                          ],
                        ),
                      ),
                    ],

                    // Daily Menu Listing
                    Expanded(
                      child: _isLoadingMenu
                          ? const Center(child: CircularProgressIndicator())
                          : Padding(
                              padding: const EdgeInsets.symmetric(horizontal: 16.0),
                              child: Builder(
                                builder: (context) {
                                  final filteredItems = _sessionFilter == 'ALL'
                                      ? _menuItems
                                      : _menuItems.where((m) => m.mealType.toLowerCase() == _sessionFilter.toLowerCase()).toList();
                                  if (filteredItems.isEmpty) {
                                    return _buildEmptyMenuState();
                                  }
                                  return ListView.builder(
                                    itemCount: filteredItems.length,
                                    itemBuilder: (context, index) {
                                      return _buildZomatoFoodCard(filteredItems[index]);
                                    },
                                  );
                                },
                              ),
                            ),
                    ),
                  ],
                ),
              ),
            ),
    );
  }



  Widget _buildDateSlider() {
    return SizedBox(
      height: 75,
      child: ListView.builder(
        scrollDirection: Axis.horizontal,
        itemCount: 7,
        itemBuilder: (context, index) {
          final date = DateTime.now().add(Duration(days: index));
          final isSelected = _selectedDateIndex == index;
          final dayName = _getDayName(date.weekday);
          final dateNum = date.day.toString().padLeft(2, '0');
          
          return GestureDetector(
            onTap: () {
              setState(() {
                _selectedDateIndex = index;
                _selectedDate = _formatDate(date);
              });
              _loadMenuItems();
            },
            child: Container(
              width: 58,
              margin: const EdgeInsets.only(right: 12),
              decoration: BoxDecoration(
                color: isSelected ? const Color(0xFFF07070) : Colors.white,
                borderRadius: BorderRadius.circular(16),
                border: Border.all(
                  color: isSelected ? const Color(0xFFF07070) : const Color(0xFFE2E8F0),
                ),
                boxShadow: isSelected
                    ? [
                        BoxShadow(
                          color: const Color(0xFFF07070).withOpacity(0.3),
                          blurRadius: 8,
                          offset: const Offset(0, 4),
                        )
                      ]
                    : [],
              ),
              child: Column(
                mainAxisAlignment: MainAxisAlignment.center,
                children: [
                  Text(
                    dayName,
                    style: TextStyle(
                      fontSize: 12,
                      fontWeight: FontWeight.bold,
                      color: isSelected ? Colors.white70 : const Color(0xFF64748B),
                    ),
                  ),
                  const SizedBox(height: 4),
                  Text(
                    dateNum,
                    style: TextStyle(
                      fontSize: 18,
                      fontWeight: FontWeight.w800,
                      color: isSelected ? Colors.white : const Color(0xFF1E293B),
                    ),
                  ),
                ],
              ),
            ),
          );
        },
      ),
    );
  }

  Widget _buildZomatoFoodCard(MenuItem item) {
    final isLocked = _isMenuLocked(item);
    return Column(
      children: [
        Padding(
          padding: const EdgeInsets.symmetric(vertical: 8.0),
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              // Left side - food info details
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    // Veg/Non-Veg + Spice level indicator + Meal Type badge
                    Row(
                      children: [
                        _buildVegIndicator(item.foodType),
                        if (item.spiceLevel != 'NONE') ...[
                          const SizedBox(width: 8),
                          _buildSpiceIndicator(item.spiceLevel),
                        ],
                        const SizedBox(width: 8),
                        _buildMealTypeBadge(item.mealType, isLocked: isLocked),
                      ],
                    ),
                    const SizedBox(height: 4),
                    // Food Name
                    Text(
                      item.foodName,
                      style: const TextStyle(
                        fontSize: 18,
                        fontWeight: FontWeight.w800,
                        color: Color(0xFF1E293B),
                        letterSpacing: -0.2,
                      ),
                    ),
                    // Popularity Badge ("Highly reordered")
                    if (item.isPopular) ...[
                      const SizedBox(height: 4),
                      Row(
                        children: [
                          Container(
                            height: 4,
                            width: 32,
                            decoration: BoxDecoration(
                              color: const Color(0xFF10B981),
                              borderRadius: BorderRadius.circular(2),
                            ),
                          ),
                          const SizedBox(width: 6),
                          const Text(
                            'Highly reordered',
                            style: TextStyle(
                              fontSize: 12,
                              fontWeight: FontWeight.w600,
                              color: Color(0xFF64748B),
                            ),
                          ),
                        ],
                      ),
                    ],
                    const SizedBox(height: 4),
                    // Mandatory Items List (e.g. Rice + Chapati + Dal)
                    if (item.mandatoryItems.isNotEmpty) ...[
                      const SizedBox(height: 6),
                      Text(
                        item.mandatoryItems.join(' + '),
                        style: const TextStyle(
                          fontSize: 15,
                          fontWeight: FontWeight.w700,
                          color: Color(0xFF1E293B),
                          height: 1.3,
                        ),
                      ),
                    ],

                    // Optional Items List (e.g. (Aloo Bhendi + Shev Bhaji))
                    if (item.optionalItems.isNotEmpty) ...[
                      const SizedBox(height: 4),
                      Text(
                        '(${item.optionalItems.map((s) => s.replaceAll(RegExp(r'^(Sukhi Bhaji|Dry Sabji|Patal Bhaji|Gravy Sabji):\s*', caseSensitive: false), '').trim()).where((s) => s.isNotEmpty).join(' + ')})',
                        style: const TextStyle(
                          fontSize: 13,
                          fontWeight: FontWeight.w600,
                          color: Color(0xFF2563EB),
                          height: 1.3,
                        ),
                      ),
                    ],
                    const SizedBox(height: 4),
                    // Description
                    if (item.description.isNotEmpty)
                      Text(
                        item.description,
                        style: TextStyle(
                          fontSize: 13,
                          color: Colors.grey[600],
                          height: 1.4,
                        ),
                        maxLines: 2,
                        overflow: TextOverflow.ellipsis,
                      ),
                    const SizedBox(height: 10),
                    // Aesthetic action buttons: Bookmark & Share
                    Row(
                      children: [
                        _buildCircleActionButton(Icons.bookmark_border_rounded),
                        const SizedBox(width: 12),
                        _buildCircleActionButton(Icons.reply_rounded, isMirror: true),
                      ],
                    ),
                  ],
                ),
              ),
              const SizedBox(width: 12),
              
              // Right side - food photo & actions
              Column(
                children: [
                  Stack(
                    clipBehavior: Clip.none,
                    alignment: Alignment.bottomCenter,
                    children: [
                      // Photo
                      Container(
                        width: 130,
                        height: 130,
                        decoration: BoxDecoration(
                          color: const Color(0xFFF8FAFC),
                          borderRadius: BorderRadius.circular(16),
                          border: Border.all(color: const Color(0xFFE2E8F0)),
                        ),
                        child: item.imageUrl != null && item.imageUrl!.isNotEmpty
                            ? ClipRRect(
                                borderRadius: BorderRadius.circular(16),
                                child: Image.network(item.imageUrl!, fit: BoxFit.cover),
                              )
                            : const Center(
                                child: Icon(
                                  Icons.restaurant_rounded,
                                  color: Color(0xFFCBD5E1),
                                  size: 40,
                                ),
                              ),
                      ),
                      // Availability Toggle Button (overlapping image bottom)
                      Positioned(
                        bottom: -15,
                        child: GestureDetector(
                          onTap: () => _toggleAvailability(item),
                          child: Container(
                            width: 112,
                            height: 36,
                            decoration: BoxDecoration(
                              color: item.isAvailable
                                  ? const Color(0xFF2563EB)
                                  : const Color(0xFFDC2626),
                              borderRadius: BorderRadius.circular(8),
                              boxShadow: [
                                BoxShadow(
                                  color: (item.isAvailable
                                          ? const Color(0xFF2563EB)
                                          : const Color(0xFFDC2626))
                                      .withOpacity(0.35),
                                  blurRadius: 8,
                                  offset: const Offset(0, 3),
                                ),
                              ],
                            ),
                            alignment: Alignment.center,
                            child: Row(
                              mainAxisAlignment: MainAxisAlignment.center,
                              children: [
                                Icon(
                                  item.isAvailable
                                      ? Icons.check_circle_rounded
                                      : Icons.cancel_rounded,
                                  color: Colors.white,
                                  size: 14,
                                ),
                                const SizedBox(width: 5),
                                Text(
                                  item.isAvailable ? 'AVAILABLE' : 'ENDED',
                                  style: const TextStyle(
                                    color: Colors.white,
                                    fontWeight: FontWeight.w800,
                                    fontSize: 12,
                                    letterSpacing: 0.5,
                                  ),
                                ),
                              ],
                            ),
                          ),
                        ),
                      ),
                      // Vendor actions popup menu (placed at top-right of image)
                      Positioned(
                        top: 4,
                        right: 4,
                        child: Container(
                          decoration: BoxDecoration(
                            color: Colors.white.withOpacity(0.9),
                            shape: BoxShape.circle,
                          ),
                          child: PopupMenuButton<String>(
                            icon: const Icon(Icons.more_vert_rounded, color: Color(0xFF475569), size: 20),
                            padding: EdgeInsets.zero,
                            constraints: const BoxConstraints(),
                            onSelected: (val) {
                              if (val == 'edit') {
                                if (isLocked) {
                                  CustomToast.show(
                                    context,
                                    'This ${item.mealType} menu cannot be edited because its meal time has passed.',
                                    isError: true,
                                  );
                                  return;
                                }
                                _showAddOrEditFoodDialog(existingItem: item);
                              } else if (val == 'copy_other') {
                                final target = item.mealType.toLowerCase() == 'lunch' ? 'Dinner' : 'Lunch';
                                _duplicateToOtherSession(item, target);
                              } else if (val == 'delete') {
                                if (isLocked) {
                                  CustomToast.show(
                                    context,
                                    'This ${item.mealType} menu cannot be removed because its meal time has passed.',
                                    isError: true,
                                  );
                                  return;
                                }
                                _confirmDeleteMenuItem(item);
                              }
                            },
                            itemBuilder: (context) => [
                              PopupMenuItem(
                                value: 'edit',
                                child: Row(
                                  children: [
                                    Icon(
                                      isLocked ? Icons.lock_outline_rounded : Icons.edit_rounded,
                                      color: isLocked ? const Color(0xFF94A3B8) : const Color(0xFF475569),
                                      size: 16,
                                    ),
                                    const SizedBox(width: 8),
                                    Text(
                                      isLocked ? 'Edit Dish (Locked)' : 'Edit Dish',
                                      style: TextStyle(
                                        fontSize: 13,
                                        color: isLocked ? const Color(0xFF94A3B8) : const Color(0xFF1E293B),
                                      ),
                                    ),
                                  ],
                                ),
                              ),
                              PopupMenuItem(
                                value: 'copy_other',
                                child: Row(
                                  children: [
                                    const Icon(Icons.copy_all_rounded, color: Color(0xFF2563EB), size: 16),
                                    const SizedBox(width: 8),
                                    Text(
                                      item.mealType.toLowerCase() == 'lunch' ? 'Copy to Dinner' : 'Copy to Lunch',
                                      style: const TextStyle(fontSize: 13, color: Color(0xFF1E293B)),
                                    ),
                                  ],
                                ),
                              ),
                              PopupMenuItem(
                                value: 'delete',
                                child: Row(
                                  children: [
                                    Icon(
                                      Icons.delete_rounded,
                                      color: isLocked ? const Color(0xFF94A3B8) : Colors.redAccent,
                                      size: 16,
                                    ),
                                    const SizedBox(width: 8),
                                    Text(
                                      isLocked ? 'Remove Dish (Locked)' : 'Remove Dish',
                                      style: TextStyle(
                                        fontSize: 13,
                                        color: isLocked ? const Color(0xFF94A3B8) : Colors.redAccent,
                                      ),
                                    ),
                                  ],
                                ),
                              ),
                            ],
                          ),
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 20),
                  const Text(
                    'customisable',
                    style: TextStyle(
                      fontSize: 11,
                      color: Color(0xFF94A3B8),
                      fontWeight: FontWeight.w500,
                    ),
                  ),
                ],
              ),
            ],
          ),
        ),
        const CustomDottedDivider(),
      ],
    );
  }

  Widget _buildVegIndicator(String type) {
    final isVeg = type == 'VEG';
    final color = isVeg ? const Color(0xFF10B981) : const Color(0xFFEF4444);
    
    return Container(
      width: 16,
      height: 16,
      decoration: BoxDecoration(
        border: Border.all(color: color, width: 1.5),
        borderRadius: BorderRadius.circular(4),
      ),
      alignment: Alignment.center,
      child: isVeg
          ? Container(
              width: 8,
              height: 8,
              decoration: BoxDecoration(
                color: color,
                shape: BoxShape.circle,
              ),
            )
          : CustomPaint(
              size: const Size(7, 7),
              painter: TrianglePainter(color: color),
            ),
    );
  }

  Widget _buildSpiceIndicator(String level) {
    String text = '';
    if (level == 'LOW') text = '🌶️';
    if (level == 'MEDIUM') text = '🌶️🌶️';
    if (level == 'HIGH') text = '🌶️🌶️🌶️';

    return Text(
      text,
      style: const TextStyle(fontSize: 13),
    );
  }

  Widget _buildCircleActionButton(IconData icon, {bool isMirror = false}) {
    return Container(
      padding: const EdgeInsets.all(8),
      decoration: BoxDecoration(
        shape: BoxShape.circle,
        border: Border.all(color: const Color(0xFFE2E8F0), width: 1),
      ),
      child: Transform(
        alignment: Alignment.center,
        transform: isMirror ? Matrix4.rotationY(3.14159) : Matrix4.identity(),
        child: Icon(
          icon,
          size: 18,
          color: const Color(0xFF64748B),
        ),
      ),
    );
  }

  Widget _buildNoHotelsState() {
    return Center(
      child: Padding(
        padding: const EdgeInsets.all(24.0),
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            Container(
              width: 100,
              height: 100,
              decoration: BoxDecoration(
                color: const Color(0xFFF07070).withOpacity(0.05),
                shape: BoxShape.circle,
              ),
              child: const Icon(Icons.storefront_rounded, size: 48, color: Color(0xFFF07070)),
            ),
            const SizedBox(height: 24),
            const Text(
              'No Properties Registered',
              style: TextStyle(fontSize: 18, fontWeight: FontWeight.bold, color: Color(0xFF1E293B)),
            ),
            const SizedBox(height: 8),
            Text(
              'You need to register a mess first before you can manage its daily food menus.',
              style: TextStyle(color: Colors.grey[600], height: 1.4),
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: 24),
            ElevatedButton.icon(
              onPressed: () async {
                final added = await Navigator.push(
                  context,
                  MaterialPageRoute(builder: (_) => const AddHotelScreen()),
                );
                if (added == true) {
                  _loadHotels();
                }
              },
              icon: const Icon(Icons.add_rounded, color: Colors.white),
              label: const Text('Register Mess', style: TextStyle(color: Colors.white, fontWeight: FontWeight.bold)),
              style: ElevatedButton.styleFrom(
                backgroundColor: const Color(0xFFF07070),
                padding: const EdgeInsets.symmetric(horizontal: 24, vertical: 12),
                shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
              ),
            ),
          ],
        ),
      ),
    );
  }

  Widget _buildSessionFilterChip(String value, String label) {
    final isSelected = _sessionFilter == value;
    return GestureDetector(
      onTap: () => setState(() => _sessionFilter = value),
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 7),
        decoration: BoxDecoration(
          color: isSelected ? const Color(0xFF0F172A) : Colors.white,
          borderRadius: BorderRadius.circular(20),
          border: Border.all(color: isSelected ? const Color(0xFF0F172A) : const Color(0xFFE2E8F0)),
        ),
        child: Text(
          label,
          style: TextStyle(
            fontSize: 12,
            fontWeight: FontWeight.w700,
            color: isSelected ? Colors.white : const Color(0xFF475569),
          ),
        ),
      ),
    );
  }

  Widget _buildEmptyMenuState() {
    return Center(
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 20),
        child: Column(
          mainAxisAlignment: MainAxisAlignment.center,
          children: [
            Icon(Icons.restaurant_menu_rounded, size: 48, color: Colors.grey[300]),
            const SizedBox(height: 14),
            Text(
              _sessionFilter == 'ALL'
                  ? 'No menu added for this date yet'
                  : 'No $_sessionFilter menu added yet',
              style: TextStyle(fontSize: 15.5, fontWeight: FontWeight.w800, color: Colors.grey[700]),
            ),
            const SizedBox(height: 6),
            Text(
              _yesterdayItems.isNotEmpty
                  ? 'Tap "Repeat Yesterday" to copy in 1 click, or Quick Add below.'
                  : 'Tap Quick Add Menu to publish today\'s thali in seconds.',
              style: TextStyle(fontSize: 13, color: Colors.grey[500]),
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: 18),
            Wrap(
              spacing: 10,
              runSpacing: 10,
              alignment: WrapAlignment.center,
              children: [
                if (_yesterdayItems.isNotEmpty)
                  ElevatedButton.icon(
                    onPressed: _isCopyingYesterday ? null : _copyYesterdayMenu,
                    icon: const Icon(Icons.content_copy_rounded, size: 18),
                    label: Text('Repeat Yesterday (${_yesterdayItems.length})'),
                    style: ElevatedButton.styleFrom(
                      backgroundColor: const Color(0xFF0F172A),
                      foregroundColor: Colors.white,
                      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
                      shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                    ),
                  ),
                ElevatedButton.icon(
                  onPressed: () => _showAddOrEditFoodDialog(),
                  icon: const Icon(Icons.add_rounded, size: 18),
                  label: const Text('Quick Add Menu'),
                  style: ElevatedButton.styleFrom(
                    backgroundColor: const Color(0xFFE23744),
                    foregroundColor: Colors.white,
                    padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
                    shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(12)),
                  ),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}

// ── Custom Painters and Additional Helper Widgets ───────────────────────────

class TrianglePainter extends CustomPainter {
  final Color color;
  TrianglePainter({required this.color});

  @override
  void paint(Canvas canvas, Size size) {
    final paint = Paint()
      ..color = color
      ..style = PaintingStyle.fill;

    final path = Path();
    path.moveTo(size.width / 2, 0);
    path.lineTo(size.width, size.height);
    path.lineTo(0, size.height);
    path.close();

    canvas.drawPath(path, paint);
  }

  @override
  bool shouldRepaint(covariant CustomPainter oldDelegate) => false;
}

class CustomDottedDivider extends StatelessWidget {
  const CustomDottedDivider({super.key});

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 2.0),
      child: LayoutBuilder(
        builder: (context, constraints) {
          final boxWidth = constraints.constrainWidth();
          const dashWidth = 4.0;
          const dashSpace = 4.0;
          final dashCount = (boxWidth / (dashWidth + dashSpace)).floor();
          return Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: List.generate(dashCount, (_) {
              return SizedBox(
                width: dashWidth,
                height: 1,
                child: DecoratedBox(
                  decoration: BoxDecoration(color: Colors.grey[300]),
                ),
              );
            }),
          );
        },
      ),
    );
  }
}
