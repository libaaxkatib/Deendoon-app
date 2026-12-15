/// Mirrors `App\Http\Resources\MessageTemplateResource` exactly.
class MessageTemplate {
  final String id;
  final String name;
  final String channel;
  final String body;
  final String createdAt;
  final String updatedAt;

  /// Position of this template in the approved display sequence (10, 20, ...
  /// 180). Null for a template outside that sequence, and absent from older
  /// API responses — see `_sortedForDisplay` in the message preview screen.
  final int? sortOrder;

  const MessageTemplate({
    required this.id,
    required this.name,
    required this.channel,
    required this.body,
    required this.createdAt,
    required this.updatedAt,
    this.sortOrder,
  });

  factory MessageTemplate.fromJson(Map<String, dynamic> json) =>
      MessageTemplate(
        id: json['id'].toString(),
        name: json['name'] as String,
        channel: json['channel'] as String,
        body: json['body'] as String,
        createdAt: json['created_at'] as String,
        updatedAt: json['updated_at'] as String,
        sortOrder: (json['sort_order'] as num?)?.toInt(),
      );
}
