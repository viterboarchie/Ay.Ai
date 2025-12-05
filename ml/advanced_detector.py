#!/usr/bin/env python3
"""
Advanced AI Text Detection System
Implements multiple detection methods like GPTZero, Originality.AI
"""

import argparse
import json
import re
import math
import statistics
from typing import Dict, List, Tuple, Optional
import sys
import os

# Optional imports for advanced features
try:
    from transformers import AutoTokenizer, AutoModel
    import torch
    HAS_TRANSFORMERS = True
except ImportError:
    HAS_TRANSFORMERS = False

try:
    import nltk
    from nltk.tokenize import sent_tokenize, word_tokenize
    HAS_NLTK = True
except ImportError:
    HAS_NLTK = False

try:
    import requests
    HAS_REQUESTS = True
except ImportError:
    HAS_REQUESTS = False


class AdvancedAIDetector:
    def __init__(self):
        self.models_loaded = False
        self.tokenizer = None
        self.model = None
        
    def load_models(self):
        """Load ML models for advanced detection"""
        if HAS_TRANSFORMERS and not self.models_loaded:
            try:
                # Use a lightweight model for perplexity calculation
                model_name = "distilbert-base-uncased"
                self.tokenizer = AutoTokenizer.from_pretrained(model_name)
                self.model = AutoModel.from_pretrained(model_name)
                self.models_loaded = True
            except Exception as e:
                print(f"Warning: Could not load transformers model: {e}", file=sys.stderr)
    
    def calculate_perplexity(self, text: str) -> float:
        """Calculate text perplexity - key metric used by GPTZero"""
        if not self.models_loaded or not HAS_TRANSFORMERS:
            return self._simple_perplexity(text)
        
        try:
            # Tokenize and encode
            inputs = self.tokenizer(text, return_tensors="pt", truncation=True, max_length=512)
            
            with torch.no_grad():
                outputs = self.model(**inputs)
                # Simplified perplexity calculation
                logits = outputs.last_hidden_state
                perplexity = torch.exp(torch.mean(logits)).item()
                return min(perplexity, 1000.0)  # Cap at reasonable value
        except Exception:
            return self._simple_perplexity(text)
    
    def _simple_perplexity(self, text: str) -> float:
        """Fallback perplexity calculation using word frequency"""
        words = text.lower().split()
        if len(words) < 2:
            return 50.0
            
        # Calculate based on word uniqueness and length variation
        unique_words = len(set(words))
        total_words = len(words)
        avg_word_length = sum(len(w) for w in words) / len(words)
        
        # Simple perplexity approximation
        perplexity = (total_words / unique_words) * (avg_word_length / 5.0) * 10
        return min(perplexity, 200.0)
    
    def calculate_burstiness(self, text: str) -> float:
        """Calculate burstiness - GPTZero's key metric for human writing"""
        sentences = sent_tokenize(text) if HAS_NLTK else text.split('.')
        sentence_lengths = [len(s.split()) for s in sentences if s.strip()]
        
        if len(sentence_lengths) < 2:
            return 0.5
        
        # Calculate variance in sentence lengths (humans vary more)
        mean_length = statistics.mean(sentence_lengths)
        variance = statistics.variance(sentence_lengths)
        
        # Burstiness score (higher = more human-like)
        burstiness = variance / (mean_length + 1)
        return min(burstiness / 10.0, 1.0)  # Normalize
    
    def analyze_linguistic_patterns(self, text: str) -> Dict[str, float]:
        """Analyze linguistic patterns like commercial detectors"""
        patterns = {
            'repetitive_phrases': 0.0,
            'formal_language': 0.0,
            'transitional_phrases': 0.0,
            'sentence_structure_variety': 0.0,
            'vocabulary_sophistication': 0.0
        }
        
        text_lower = text.lower()
        sentences = sent_tokenize(text) if HAS_NLTK else text.split('.')
        
        # AI-common transitional phrases
        transitions = [
            'furthermore', 'moreover', 'in addition', 'however', 'nevertheless',
            'consequently', 'therefore', 'thus', 'hence', 'additionally',
            'it is important to note', 'it should be noted', 'it is worth mentioning'
        ]
        
        transition_count = sum(1 for phrase in transitions if phrase in text_lower)
        patterns['transitional_phrases'] = min(transition_count / len(sentences), 1.0)
        
        # Formal language indicators
        formal_words = [
            'utilize', 'demonstrate', 'establish', 'facilitate', 'implement',
            'comprehensive', 'significant', 'substantial', 'considerable'
        ]
        
        words = text_lower.split()
        formal_count = sum(1 for word in formal_words if word in words)
        patterns['formal_language'] = min(formal_count / len(words) * 10, 1.0)
        
        # Sentence structure variety (humans vary more)
        sentence_starters = [s.split()[0] if s.split() else '' for s in sentences]
        unique_starters = len(set(sentence_starters))
        if len(sentences) > 0:
            patterns['sentence_structure_variety'] = unique_starters / len(sentences)
        
        return patterns
    
    def detect_ai_signatures(self, text: str) -> Dict[str, any]:
        """Main detection function combining multiple methods"""
        
        # Load models if available
        self.load_models()
        
        # Basic metrics
        word_count = len(text.split())
        char_count = len(text)
        
        if word_count < 10:
            return {
                'error': 'Text too short for reliable analysis',
                'min_words_required': 10
            }
        
        # Core detection metrics
        perplexity = self.calculate_perplexity(text)
        burstiness = self.calculate_burstiness(text)
        linguistic_patterns = self.analyze_linguistic_patterns(text)
        
        # AI-specific phrase detection
        ai_phrases = [
            r'\bas an ai\b', r'\bi am an ai\b', r'\bi\'m an ai\b',
            r'\blanguage model\b', r'\bi cannot\b', r'\bi can\'t\b',
            r'\bi don\'t have\b', r'\bi am not able\b',
            r'\bit\'s important to note\b', r'\bplease note\b'
        ]
        
        ai_phrase_count = sum(1 for phrase in ai_phrases if re.search(phrase, text, re.IGNORECASE))
        
        # Calculate composite AI probability
        ai_probability = 0.0
        
        # Perplexity contribution (low perplexity = more AI-like)
        if perplexity < 20:
            ai_probability += 0.3
        elif perplexity < 50:
            ai_probability += 0.2
        elif perplexity < 100:
            ai_probability += 0.1
        
        # Burstiness contribution (low burstiness = more AI-like)
        if burstiness < 0.2:
            ai_probability += 0.25
        elif burstiness < 0.4:
            ai_probability += 0.15
        
        # Linguistic patterns contribution
        ai_probability += linguistic_patterns['transitional_phrases'] * 0.2
        ai_probability += linguistic_patterns['formal_language'] * 0.15
        ai_probability -= linguistic_patterns['sentence_structure_variety'] * 0.1
        
        # AI phrases (strong indicator)
        if ai_phrase_count > 0:
            ai_probability += min(ai_phrase_count * 0.2, 0.4)
        
        # Normalize and cap
        ai_probability = max(0.0, min(1.0, ai_probability))
        
        # Generate detailed analysis
        return {
            'ai_probability': round(ai_probability, 4),
            'human_probability': round(1.0 - ai_probability, 4),
            'confidence': 'high' if abs(ai_probability - 0.5) > 0.3 else 'medium' if abs(ai_probability - 0.5) > 0.15 else 'low',
            'metrics': {
                'perplexity': round(perplexity, 2),
                'burstiness': round(burstiness, 4),
                'word_count': word_count,
                'sentence_count': len(sent_tokenize(text)) if HAS_NLTK else len(text.split('.')),
                'ai_phrases_detected': ai_phrase_count
            },
            'linguistic_analysis': {
                'transitional_phrases': round(linguistic_patterns['transitional_phrases'], 4),
                'formal_language': round(linguistic_patterns['formal_language'], 4),
                'sentence_variety': round(linguistic_patterns['sentence_structure_variety'], 4)
            },
            'classification': 'AI-generated' if ai_probability > 0.7 else 'Possibly AI-generated' if ai_probability > 0.5 else 'Likely Human' if ai_probability < 0.3 else 'Mixed/Uncertain',
            'model_version': 'advanced_v1.0'
        }


def main():
    parser = argparse.ArgumentParser(description="Advanced AI Text Detector")
    parser.add_argument("--path", required=True, help="Path to text file")
    parser.add_argument("--type", choices=["text"], default="text")
    parser.add_argument("--detailed", action="store_true", help="Show detailed analysis")
    
    args = parser.parse_args()
    
    try:
        with open(args.path, 'r', encoding='utf-8', errors='ignore') as f:
            text = f.read().strip()
        
        if not text:
            print(json.dumps({"error": "Empty file"}))
            return 1
        
        detector = AdvancedAIDetector()
        result = detector.detect_ai_signatures(text)
        
        if 'error' in result:
            print(json.dumps(result))
            return 1
        
        # Format output for compatibility with existing system
        output = {
            'label': 'ai_suspected' if result['ai_probability'] > 0.5 else 'human_suspected',
            'score': result['ai_probability'],
            'model_version': result['model_version']
        }
        
        if args.detailed:
            output['detailed_analysis'] = result
        
        print(json.dumps(output))
        return 0
        
    except Exception as e:
        print(json.dumps({"error": str(e)}))
        return 1


if __name__ == "__main__":
    sys.exit(main())