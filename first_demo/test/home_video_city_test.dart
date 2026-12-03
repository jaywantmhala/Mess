import 'package:flutter_test/flutter_test.dart';
import 'package:first_demo/models/address_data.dart';
import 'package:first_demo/widgets/customer_guide_video_card.dart';

void main() {
  group('CustomerGuideVideoCard city-based asset resolution', () {
    test('returns pune video when saved address city or district is Pune', () {
      const puneAddr = AddressData(
        fullAddress: 'Kothrud, Pune, Maharashtra',
        city: 'Pune',
        district: 'Pune',
        pincode: '411038',
      );

      expect(
        CustomerGuideVideoCard.resolveAssetForLocation(savedAddress: puneAddr),
        CustomerGuideVideoCard.puneVideoAsset,
      );
    });

    test('returns pune video for 411xxx Pune pincode even without city field', () {
      const pincodeOnlyAddr = AddressData(
        fullAddress: 'Flat 402, Wakad',
        pincode: '411057',
      );

      expect(
        CustomerGuideVideoCard.resolveAssetForLocation(
          savedAddress: pincodeOnlyAddr,
        ),
        CustomerGuideVideoCard.puneVideoAsset,
      );
    });

    test('returns pune video from GPS coordinates when no saved address exists', () {
      expect(
        CustomerGuideVideoCard.resolveAssetForLocation(
          latitude: 18.5204,
          longitude: 73.8567,
        ),
        CustomerGuideVideoCard.puneVideoAsset,
      );
    });

    test('keeps default video when non-Pune city is explicitly selected', () {
      const nagpurAddr = AddressData(
        fullAddress: 'MIDC, Nagpur, Maharashtra',
        city: 'Nagpur',
        district: 'Nagpur',
        pincode: '440016',
        latitude: 21.1458,
        longitude: 79.0882,
      );

      expect(
        CustomerGuideVideoCard.resolveAssetForLocation(
          savedAddress: nagpurAddr,
          latitude: 18.5204,
          longitude: 73.8567,
        ),
        CustomerGuideVideoCard.defaultVideoAsset,
      );
    });

    test('keeps default video for non-Pune GPS coordinates or unknown location', () {
      expect(
        CustomerGuideVideoCard.resolveAssetForLocation(
          latitude: 19.0760,
          longitude: 72.8777,
        ),
        CustomerGuideVideoCard.defaultVideoAsset,
      );
      expect(
        CustomerGuideVideoCard.resolveAssetForLocation(
          latitude: 0.0,
          longitude: 0.0,
        ),
        CustomerGuideVideoCard.defaultVideoAsset,
      );
      expect(
        CustomerGuideVideoCard.resolveAssetForLocation(),
        CustomerGuideVideoCard.defaultVideoAsset,
      );
    });
  });
}
