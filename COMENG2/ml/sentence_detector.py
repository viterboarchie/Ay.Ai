#!/usr/bin/env python3
"""
Enhanced detector with sentence-by-sentence analysis like GPTZero
"""

import json
import re
import sys
import os
import argparse
from typing import List, Dict, Tuple, Any
import statistics

def split_into_sentences(text: str) -> List[str]:
    """Split text into sentences with better accuracy"""
    # Enhanced sentence splitting - handles various punctuation patterns
    sentences = re.split(r'[.!?]+\s*', text.strip())
    return [s.strip() for s in sentences if s.strip()]

def analyze_sentence(sentence: str) -> Dict[str, Any]:
    """Analyze individual sentence for AI indicators"""
    words = sentence.split()
    word_count = len(words)
    
    if word_count == 0:
        return {'ai_probability': 0.0, 'word_count': 0, 'indicators': []}
    
    indicators = []
    ai_score = 0.0
    
    # Check for AI-specific phrases
    ai_phrases = [
        r'\bas an ai\b', r'\blanguage model\b', r'\bi cannot\b', r'\bi can\'t\b',
        r'\bit\'s important to note\b', r'\bplease note\b', r'\bfurthermore\b',
        r'\bmoreover\b', r'\bhowever\b', r'\bnevertheless\b', r'\bconsequently\b'
    ]
    
    sentence_lower = sentence.lower()
    for phrase_pattern in ai_phrases:
        if re.search(phrase_pattern, sentence_lower):
            ai_score += 0.3
            indicators.append('AI-specific phrase detected')
            break
    
    # Check sentence length (AI tends to be more consistent)
    if word_count > 25:  # Very long sentences
        ai_score += 0.1
        indicators.append('Unusually long sentence')
    elif word_count < 5:  # Very short sentences
        ai_score += 0.05
        indicators.append('Very short sentence')
    
    # Check for formal language
    formal_words = ['utilize', 'demonstrate', 'establish', 'facilitate', 'implement', 
                   'comprehensive', 'significant', 'substantial', 'considerable']
    formal_count = sum(1 for word in formal_words if word in sentence_lower)
    if formal_count > 0:
        ai_score += formal_count * 0.1
        indicators.append('Formal vocabulary detected')
    
    # Check for transitional phrases at sentence start
    transition_starters = ['furthermore', 'moreover', 'however', 'therefore', 'consequently', 
                          'additionally', 'in addition', 'nevertheless']
    if any(sentence_lower.startswith(starter) for starter in transition_starters):
        ai_score += 0.2
        indicators.append('AI-like transition word')
    
    # Check for repetitive structure patterns
    if re.search(r'\b(the|a|an)\s+\w+\s+(is|are|was|were)\b', sentence_lower):
        structure_matches = len(re.findall(r'\b(the|a|an)\s+\w+\s+(is|are|was|were)\b', sentence_lower))
        if structure_matches > 1:
            ai_score += 0.1
            indicators.append('Repetitive sentence structure')
    
    # Normalize score
    ai_probability = min(1.0, max(0.0, ai_score))
    
    return {
        'ai_probability': ai_probability,
        'word_count': word_count,
        'indicators': indicators,
        'formal_word_count': formal_count if 'formal_count' in locals() else 0
    }

def calculate_overall_metrics(sentences_analysis: List[Dict]) -> Dict:
    """Calculate document-level metrics"""
    if not sentences_analysis:
        return {'overall_ai_probability': 0.0, 'confidence': 'low'}
    
    # Calculate average AI probability
    ai_scores = [s['ai_probability'] for s in sentences_analysis]
    overall_score = statistics.mean(ai_scores)
    
    # Calculate burstiness (variation in AI scores across sentences)
    if len(ai_scores) > 1:
        burstiness = statistics.stdev(ai_scores)
    else:
        burstiness = 0.0
    
    # High burstiness = more human-like (humans vary more)
    # Low burstiness = more AI-like (AI is more consistent)
    if burstiness < 0.1:  # Very consistent scores
        overall_score += 0.1  # Slightly more AI-like
    elif burstiness > 0.3:  # Very varied scores
        overall_score -= 0.1  # Slightly more human-like
    
    # Determine confidence
    if overall_score > 0.8 or overall_score < 0.2:
        confidence = 'high'
    elif overall_score > 0.65 or overall_score < 0.35:
        confidence = 'medium'
    else:
        confidence = 'low'
    
    return {
        'overall_ai_probability': min(1.0, max(0.0, overall_score)),
        'confidence': confidence,
        'burstiness': burstiness,
        'sentence_count': len(sentences_analysis),
        'high_ai_sentences': sum(1 for s in sentences_analysis if s['ai_probability'] > 0.7),
        'low_ai_sentences': sum(1 for s in sentences_analysis if s['ai_probability'] < 0.3)
    }

def detect_with_sentence_analysis(text: str) -> Dict:
    """Main detection function with sentence-by-sentence analysis"""
    
    if len(text.strip()) < 20:
        return {
            'error': 'Text too short for sentence analysis',
            'minimum_length': 20
        }
    
    # Split into sentences
    sentences = split_into_sentences(text)
    
    if len(sentences) < 2:
        return {
            'error': 'Need at least 2 sentences for reliable analysis',
            'sentences_found': len(sentences)
        }
    
    # Analyze each sentence
    sentences_analysis = []
    for i, sentence in enumerate(sentences):
        analysis = analyze_sentence(sentence)
        analysis['sentence_index'] = i
        analysis['sentence_text'] = sentence
        sentences_analysis.append(analysis)
    
    # Calculate overall metrics
    overall_metrics = calculate_overall_metrics(sentences_analysis)
    
    # Generate classification
    ai_prob = overall_metrics['overall_ai_probability']
    if ai_prob > 0.75:
        classification = 'Highly likely AI-generated'
    elif ai_prob > 0.6:
        classification = 'Likely AI-generated'
    elif ai_prob > 0.4:
        classification = 'Mixed or uncertain'
    elif ai_prob > 0.25:
        classification = 'Likely human-written'
    else:
        classification = 'Highly likely human-written'
    
    return {
        'overall_analysis': {
            'ai_probability': round(ai_prob, 4),
            'human_probability': round(1.0 - ai_prob, 4),
            'classification': classification,
            'confidence': overall_metrics['confidence']
        },
        'sentence_analysis': sentences_analysis,
        'document_metrics': {
            'total_sentences': overall_metrics['sentence_count'],
            'high_ai_sentences': overall_metrics['high_ai_sentences'],
            'low_ai_sentences': overall_metrics['low_ai_sentences'],
            'burstiness_score': round(overall_metrics['burstiness'], 4),
            'total_words': sum(s['word_count'] for s in sentences_analysis)
        },
        'model_version': 'sentence_analyzer_v1.0'
    }

def main():
    parser = argparse.ArgumentParser(description="Sentence-by-sentence AI detector")
    parser.add_argument("--path", required=True, help="Path to text file")
    parser.add_argument("--type", choices=["text"], default="text")
    parser.add_argument("--detailed", action="store_true", help="Include sentence analysis")
    
    args = parser.parse_args()
    
    try:
        with open(args.path, 'r', encoding='utf-8', errors='ignore') as f:
            text = f.read().strip()
        
        if not text:
            print(json.dumps({"error": "Empty file"}))
            return 1
        
        # Run sentence analysis
        result = detect_with_sentence_analysis(text)
        
        if 'error' in result:
            print(json.dumps(result))
            return 1
        
        # Format for compatibility with existing system
        output = {
            'label': 'ai_suspected' if result['overall_analysis']['ai_probability'] > 0.5 else 'ai_not_suspected',
            'score': result['overall_analysis']['ai_probability'],
            'model_version': result['model_version']
        }
        
        if args.detailed:
            output['sentence_analysis'] = result
        
        print(json.dumps(output))
        return 0
        
    except Exception as e:
        print(json.dumps({"error": str(e)}))
        return 1

if __name__ == "__main__":
    sys.exit(main())