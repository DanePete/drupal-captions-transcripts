<?php

declare(strict_types=1);

namespace Drupal\captions_transcripts\WebVtt;

/**
 * A node in the tree that WebVTT cue text parses into.
 *
 * Text nodes hold decoded text: character references are already resolved,
 * so the value must be escaped before it is written into HTML.
 */
final class CueNode {

  /**
   * Child nodes, for internal node types.
   *
   * @var list<\Drupal\captions_transcripts\WebVtt\CueNode>
   */
  public array $children = [];

  /**
   * Constructs a CueNode.
   *
   * @param \Drupal\captions_transcripts\WebVtt\NodeType $type
   *   The node type.
   * @param string $value
   *   The text of a text node, or the voice name of a voice node.
   * @param list<string> $classes
   *   The applicable classes.
   * @param string|null $language
   *   The applicable language, if a <lang> span or a fallback set one.
   * @param int|null $timestamp
   *   The time of a timestamp node, in milliseconds.
   */
  public function __construct(
    public readonly NodeType $type,
    public readonly string $value = '',
    public readonly array $classes = [],
    public readonly ?string $language = NULL,
    public readonly ?int $timestamp = NULL,
  ) {}

  /**
   * Appends a child node.
   */
  public function append(CueNode $child): CueNode {
    $this->children[] = $child;
    return $child;
  }

  /**
   * Gets the plain text of this node and its descendants.
   *
   * @param bool $include_ruby_text
   *   Whether to include ruby annotations. The spec leaves them out of
   *   chapter titles; a transcript reads better without them too.
   */
  public function textContent(bool $include_ruby_text = FALSE): string {
    if ($this->type === NodeType::Text) {
      return $this->value;
    }
    if ($this->type === NodeType::RubyText && !$include_ruby_text) {
      return '';
    }
    $text = '';
    foreach ($this->children as $child) {
      $text .= $child->textContent($include_ruby_text);
    }
    return $text;
  }

  /**
   * Whether the tree under this node has any markup other than text.
   */
  public function hasMarkup(): bool {
    foreach ($this->children as $child) {
      if ($child->type !== NodeType::Text) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
